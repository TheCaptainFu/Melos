/**
 * @file
 * The door scanner: reads cards from the camera one after another, sends
 * each to the site (which records the attendance), and shows the answer —
 * green, blue or red, with a beep — for a few seconds.
 *
 * Reads with the browser's own BarcodeDetector where there is one (Chrome
 * on Android), else with jsQR (loaded only then). The same card held up
 * for a while is sent once, not every frame.
 *
 * With a USB/Bluetooth card reader (config.usb) there is no camera: the
 * reader "types" the card's link and Enter, and the page catches the keys.
 * It goes by which key was pressed, not by the letter it gave, so a
 * computer left on the Greek keyboard reads the card just the same.
 * A reader set up as a serial port (COM) is read straight from the port
 * instead (Chrome/Edge on a computer): then the page needs no focus and
 * the computer can be used for other work meanwhile.
 */
(function () {
  'use strict';

  var config = window.ggScanner;
  var text = config.text;
  var video = document.querySelector('.camera');
  var startScreen = document.querySelector('[data-start]');
  var errorScreen = document.querySelector('[data-error]');
  var resultBox = document.querySelector('[data-result]');
  var countBox = document.querySelector('[data-count]');

  var csrfToken = null;
  var detector = null;
  var canvas = document.createElement('canvas');
  var context = canvas.getContext('2d', { willReadFrequently: true });
  var busy = false;
  var lastCode = null;
  var lastAt = 0;
  var audio = null;
  // Cards read by a USB reader while an answer was up, in turn.
  var queue = [];

  // How long an answer stays up, and how soon the same card counts again.
  var SHOW_MS = 2600;
  var SAME_CARD_MS = 6000;

  function showError(message) {
    errorScreen.querySelector('[data-error-text]').textContent = message;
    errorScreen.hidden = false;
    startScreen.hidden = true;
  }

  function loadJsQr() {
    return new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = config.jsqrUrl;
      script.onload = resolve;
      script.onerror = reject;
      document.head.appendChild(script);
    });
  }

  function chooseReader() {
    if ('BarcodeDetector' in window) {
      return window.BarcodeDetector.getSupportedFormats().then(function (formats) {
        if (formats.indexOf('qr_code') !== -1) {
          detector = new window.BarcodeDetector({ formats: ['qr_code'] });
          return;
        }
        return loadJsQr();
      }).catch(loadJsQr);
    }
    return loadJsQr();
  }

  function read() {
    if (!video.videoWidth) {
      return Promise.resolve(null);
    }
    if (detector) {
      return detector.detect(video).then(function (codes) {
        return codes.length ? codes[0].rawValue : null;
      });
    }
    // jsQR: a downscaled frame is plenty for a card held up close.
    var scale = Math.min(1, 640 / video.videoWidth);
    canvas.width = Math.round(video.videoWidth * scale);
    canvas.height = Math.round(video.videoHeight * scale);
    context.drawImage(video, 0, 0, canvas.width, canvas.height);
    var frame = context.getImageData(0, 0, canvas.width, canvas.height);
    var found = window.jsQR(frame.data, frame.width, frame.height, { inversionAttempts: 'dontInvert' });
    return Promise.resolve(found ? found.data : null);
  }

  function beep(ok) {
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      if (audio.state === 'suspended') {
        audio.resume();
      }
      var oscillator = audio.createOscillator();
      var gain = audio.createGain();
      oscillator.frequency.value = ok ? 880 : 220;
      gain.gain.value = 0.15;
      oscillator.connect(gain);
      gain.connect(audio.destination);
      oscillator.start();
      oscillator.stop(audio.currentTime + (ok ? 0.15 : 0.45));
    }
    catch (e) {
      // No sound is fine.
    }
  }

  function element(tag, className, content) {
    var node = document.createElement(tag);
    node.className = className;
    if (content) {
      node.textContent = content;
    }
    return node;
  }

  // The same markup as templates/gg-members-attendance-result.html.twig.
  function show(result) {
    var box = element('div', 'result result--' + result.state);
    if (result.photo) {
      var photo = element('img', 'result__photo');
      photo.src = result.photo;
      photo.alt = '';
      box.appendChild(photo);
    }
    else if (result.name) {
      box.appendChild(element('span', 'result__photo result__photo--initial', result.name.charAt(0).toUpperCase()));
    }
    if (result.state === 'unknown') {
      box.appendChild(element('p', 'result__title', text.unknown));
      box.appendChild(element('p', 'result__note', text.seeCoach));
    }
    else {
      box.appendChild(element('p', 'result__name', result.name));
      if (result.class_name) {
        box.appendChild(element('p', 'result__class', result.class_name));
      }
      var titles = { ok: text.welcome, again: text.again, inactive: text.inactive };
      var notes = { ok: result.time, again: result.time, inactive: text.seeCoach };
      box.appendChild(element('p', 'result__title', titles[result.state]));
      box.appendChild(element('p', 'result__note', notes[result.state]));
    }
    resultBox.replaceChildren(box);
    resultBox.hidden = false;
    if (typeof result.today === 'number') {
      countBox.textContent = text.count.replace('@count', result.today);
    }
    beep(result.state === 'ok' || result.state === 'again');
    // Already in today: a second short beep, told apart by ear (the
    // computer may be busy with other work, the page out of sight).
    if (result.state === 'again') {
      setTimeout(function () { beep(true); }, 220);
    }
    if (navigator.vibrate) {
      navigator.vibrate(result.state === 'ok' ? 80 : [80, 60, 80]);
    }
    setTimeout(function () {
      resultBox.hidden = true;
      busy = false;
      if (queue.length) {
        send(queue.shift());
      }
    }, SHOW_MS);
  }

  function send(code) {
    busy = true;
    fetch(config.recordUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ code: code })
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error(response.status);
        }
        return response.json();
      })
      .then(show)
      .catch(function () {
        // Let the same card be tried again straight away.
        lastCode = null;
        show({ state: 'unknown', name: null });
        resultBox.querySelector('.result__title').textContent = text.offline;
        resultBox.querySelector('.result__note').textContent = '';
      });
  }

  function loop() {
    if (busy) {
      requestAnimationFrame(loop);
      return;
    }
    read().then(function (code) {
      var now = Date.now();
      if (code && !(code === lastCode && now - lastAt < SAME_CARD_MS)) {
        lastCode = code;
        lastAt = now;
        send(code);
      }
      else if (code) {
        lastAt = now;
      }
    }).catch(function () {}).then(function () {
      setTimeout(function () { requestAnimationFrame(loop); }, detector ? 120 : 200);
    });
  }

  // Keeps the door device's screen on while the scanner is open.
  function keepAwake() {
    if (navigator.wakeLock) {
      navigator.wakeLock.request('screen').catch(function () {});
    }
  }

  // USB reader: the character a key gives on an English keyboard,
  // whatever the computer's keyboard language. Letters by their key, in
  // the case the key gave (Shift and Caps Lock both show there); digits
  // stay digits even with Shift (a reader typing too fast can hold Shift
  // a moment too long); other Latin characters as typed, and on another
  // language's keyboard by their key. The card's code has no other symbols.
  var SYMBOLS = { Minus: ['-', '_'], Slash: ['/', '?'], Period: ['.', '>'], Semicolon: [';', ':'], Equal: ['=', '+'] };

  function keyChar(event) {
    var code = event.code || '';
    var key = event.key && event.key.length === 1 ? event.key : '';
    var latin = /^[ -~]$/.test(key);
    var match;
    if ((match = /^Key([A-Z])$/.exec(code))) {
      var upper = key && key.toLowerCase() !== key.toUpperCase()
        ? key === key.toUpperCase()
        : event.shiftKey !== Boolean(event.getModifierState && event.getModifierState('CapsLock'));
      return upper ? match[1] : match[1].toLowerCase();
    }
    if ((match = /^(?:Digit|Numpad)([0-9])$/.exec(code))) {
      return match[1];
    }
    if (latin) {
      return key;
    }
    if (SYMBOLS[code]) {
      return SYMBOLS[code][event.shiftKey ? 1 : 0];
    }
    return null;
  }

  function startUsb() {
    var buffer = '';
    var lastKey = 0;
    var flushTimer = null;
    var paused = document.querySelector('[data-paused]');
    var serialButton = document.querySelector('[data-serial-connect]');
    var serialStatus = document.querySelector('[data-serial-status]');
    var serialOn = false;

    function submitCode(code) {
      code = code.trim();
      if (code.length < 20) {
        return;
      }
      if (busy) {
        queue.push(code);
        return;
      }
      send(code);
    }

    function submit() {
      clearTimeout(flushTimer);
      var code = buffer;
      buffer = '';
      submitCode(code);
    }

    document.addEventListener('keydown', function (event) {
      if (event.ctrlKey || event.altKey || event.metaKey) {
        return;
      }
      var now = Date.now();
      // A reader types a whole card in a fraction of a second; a pause
      // means what came before was something else.
      if (now - lastKey > 400) {
        buffer = '';
      }
      lastKey = now;
      if (event.key === 'Enter' || event.code === 'Enter' || event.code === 'NumpadEnter') {
        event.preventDefault();
        submit();
        return;
      }
      var character = keyChar(event);
      if (character === null) {
        return;
      }
      event.preventDefault();
      buffer += character;
      // Readers set up without Enter: the card ends when the typing stops.
      clearTimeout(flushTimer);
      flushTimer = setTimeout(submit, 300);
    });

    // Typing reaches the page only while it has the focus; a COM reader
    // needs none.
    function focusChanged() {
      paused.hidden = serialOn || document.hasFocus();
    }
    window.addEventListener('blur', focusChanged);
    window.addEventListener('focus', focusChanged);
    paused.addEventListener('click', function () {
      window.focus();
      focusChanged();
    });

    // The reader as a serial port (COM).
    function setSerial(on, message) {
      serialOn = on;
      serialStatus.textContent = message;
      serialStatus.hidden = !message;
      serialStatus.classList.toggle('is-on', on);
      serialButton.hidden = on;
      focusChanged();
    }

    function readPort(port) {
      var line = '';
      var lineTimer = null;
      var decoder = new TextDecoder();
      var reader;
      return port.open({ baudRate: 9600 })
        .catch(function (error) {
          // Already open (e.g. the reader plugged back in): go on reading.
          if (!port.readable) {
            throw error;
          }
        })
        .then(function () {
          setSerial(true, text.serialOn);
          reader = port.readable.getReader();
          function next() {
            return reader.read().then(function (chunk) {
              if (chunk.done) {
                return;
              }
              line += decoder.decode(chunk.value, { stream: true });
              var parts = line.split(/[\r\n]+/);
              line = parts.pop();
              parts.forEach(submitCode);
              // A reader set up without an ending: the card ends when
              // the characters stop coming.
              clearTimeout(lineTimer);
              if (line) {
                lineTimer = setTimeout(function () {
                  var rest = line;
                  line = '';
                  submitCode(rest);
                }, 300);
              }
              return next();
            });
          }
          return next();
        })
        .catch(function () {})
        .then(function () {
          if (reader) {
            reader.releaseLock();
          }
          port.close().catch(function () {});
          setSerial(false, text.serialLost);
        });
    }

    // COM readers only in Chrome/Edge on a computer, over https://: say
    // why there is no button rather than leave it out unexplained.
    if (!('serial' in navigator)) {
      serialStatus.textContent = window.isSecureContext ? text.serialBrowser : text.serialInsecure;
      serialStatus.classList.add('is-note');
      serialStatus.hidden = false;
    }
    else {
      serialButton.hidden = false;
      serialButton.addEventListener('click', function () {
        navigator.serial.requestPort().then(readPort).catch(function () {});
      });
      // A reader chosen before: straight on, and again when plugged back in.
      navigator.serial.getPorts().then(function (ports) {
        if (ports.length) {
          readPort(ports[0]);
        }
      });
      navigator.serial.addEventListener('connect', function (event) {
        if (!serialOn) {
          readPort(event.target);
        }
      });
    }

    // Opens straight away, no "start" tap — but browsers let a page make
    // sound only after a tap or a key (a keyboard reader's typing counts).
    // Until then, a note to tap; a COM reader types nothing.
    var soundNote = document.querySelector('[data-sound]');
    try {
      audio = new (window.AudioContext || window.webkitAudioContext)();
    }
    catch (e) {
      // No sound is fine.
    }
    function soundCheck() {
      soundNote.hidden = !audio || audio.state !== 'suspended';
    }
    function unlockSound() {
      if (audio && audio.state === 'suspended') {
        audio.resume().then(soundCheck);
      }
    }
    document.addEventListener('pointerdown', unlockSound);
    document.addEventListener('keydown', unlockSound);
    if (audio) {
      audio.onstatechange = soundCheck;
    }
    setTimeout(soundCheck, 300);
    // The door's home page opens this one from now on, on this device.
    try {
      localStorage.setItem('ggScannerMode', 'usb');
    }
    catch (e) {
      // Private browsing: the door keeps the camera first.
    }
    keepAwake();
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') {
        keepAwake();
      }
    });
    fetch(config.tokenUrl, { credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (token) {
        csrfToken = token;
        focusChanged();
      })
      .catch(function () {
        showError(text.offline);
      });
  }

  function start() {
    if (!window.isSecureContext || !navigator.mediaDevices) {
      showError(text.insecure);
      return;
    }
    startScreen.hidden = true;
    beep(true);
    try {
      localStorage.setItem('ggScannerMode', 'camera');
    }
    catch (e) {
      // Fine.
    }
    Promise.all([
      fetch(config.tokenUrl, { credentials: 'same-origin' }).then(function (r) { return r.text(); }),
      navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } }, audio: false }),
      chooseReader()
    ]).then(function (values) {
      csrfToken = values[0];
      video.srcObject = values[1];
      return video.play();
    }).then(function () {
      keepAwake();
      document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
          keepAwake();
        }
      });
      loop();
    }).catch(function () {
      showError(text.noCamera);
    });
  }

  if (config.usb) {
    startUsb();
  }
  else {
    startScreen.querySelector('button').addEventListener('click', start);
  }
  // For tests: what a scanned card would do, without a camera.
  window.ggScanner.handle = function (code) {
    if (!csrfToken) {
      return fetch(config.tokenUrl, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (t) { csrfToken = t; send(code); });
    }
    send(code);
  };
})();
