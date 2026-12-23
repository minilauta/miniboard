// NOTE: whatwg-fetch is imported after this file, it checks the features when it is loaded, see index.js

// console, console.time
// IE: 11 (time/timeEnd), 8-9 only have a console while the developer tools are open, FF: 10+
(function (win) {
  const con = win.console = win.console || {};
  ['log', 'warn', 'error', 'time', 'timeEnd'].forEach(function (name) {
    if (!con[name]) {
      con[name] = function () {};
    }
  });
})(window);

// Element.prototype.matches
// IE: 9+ (msMatchesSelector), FF: 3.6+ (mozMatchesSelector), standard: FF34+
(function (proto) {
  if (proto.hasOwnProperty('matches')) {
    return;
  }
  Object.defineProperty(proto, 'matches', {
    configurable: true,
    enumerable: true,
    writable: true,
    value: proto.msMatchesSelector ||
      proto.mozMatchesSelector ||
      proto.webkitMatchesSelector
  });
})(Element.prototype);

// Element.prototype.closest
// IE: none, FF: 35+
(function (proto) {
  if (proto.hasOwnProperty('closest')) {
    return;
  }
  Object.defineProperty(proto, 'closest', {
    configurable: true,
    enumerable: true,
    writable: true,
    value: function closest(s) {
      var el = this;
      do {
        if (el.matches(s)) return el;
        el = el.parentElement;
      } while (el !== null);
      return null;
    }
  });
})(Element.prototype);

// Element.prototype.replaceChildren
// IE: none, FF: 78+
(function (proto) {
  if (proto.hasOwnProperty('replaceChildren')) {
    return;
  }
  Object.defineProperty(proto, 'replaceChildren', {
    configurable: true,
    enumerable: true,
    writable: true,
    value: function replaceChildren() {
      while (this.lastChild) this.removeChild(this.lastChild);
      this.append.apply(this, arguments);
    }
  });
})(Element.prototype);

// HTMLFormElement.prototype.requestSubmit
// IE: none, FF: 75+
(function (proto) {
  if (proto.hasOwnProperty('requestSubmit')) {
    return;
  }
  Object.defineProperty(proto, 'requestSubmit', {
    configurable: true,
    enumerable: true,
    writable: true,
    value: function requestSubmit(submitter) {
      if (submitter) {
        submitter.click();
        return;
      }

      // NOTE: submit() does not fire the submit event, a click on a submit button does
      submitter = document.createElement('input');
      submitter.type = 'submit';
      submitter.style.display = 'none';
      this.appendChild(submitter);
      submitter.click();
      this.removeChild(submitter);
    }
  });
})(HTMLFormElement.prototype);

// window.scrollX / window.scrollY
// IE: none (use pageXOffset/pageYOffset)
(function (win) {
  if (!('scrollX' in win)) {
    Object.defineProperty(win, 'scrollX', { get: function () { return win.pageXOffset; } });
    Object.defineProperty(win, 'scrollY', { get: function () { return win.pageYOffset; } });
  }
})(window);

// Source: https://github.com/jserz/js_piece/blob/master/DOM/ParentNode/append()/append().md
(function (arr) {
  arr.forEach(function (item) {
    if (item.hasOwnProperty('append')) {
      return;
    }
    Object.defineProperty(item, 'append', {
      configurable: true,
      enumerable: true,
      writable: true,
      value: function append() {
        var argArr = Array.prototype.slice.call(arguments),
          docFrag = document.createDocumentFragment();

        argArr.forEach(function (argItem) {
          var isNode = argItem != null && argItem.nodeType != null;
          docFrag.appendChild(isNode ? argItem : document.createTextNode(String(argItem)));
        });

        this.appendChild(docFrag);
      }
    });
  });
})([Element.prototype, Document.prototype, DocumentFragment.prototype]);

// Source: https://github.com/jserz/js_piece/blob/master/DOM/ParentNode/prepend()/prepend().md
(function (arr) {
  arr.forEach(function (item) {
    if (item.hasOwnProperty('prepend')) {
      return;
    }
    Object.defineProperty(item, 'prepend', {
      configurable: true,
      enumerable: true,
      writable: true,
      value: function prepend() {
        var argArr = Array.prototype.slice.call(arguments),
          docFrag = document.createDocumentFragment();

        argArr.forEach(function (argItem) {
          var isNode = argItem != null && argItem.nodeType != null;
          docFrag.appendChild(isNode ? argItem : document.createTextNode(String(argItem)));
        });

        this.insertBefore(docFrag, this.firstChild);
      }
    });
  });
})([Element.prototype, Document.prototype, DocumentFragment.prototype]);

// Source: https://github.com/jserz/js_piece/blob/master/DOM/ChildNode/remove()/remove().md
(function (arr) {
	arr.forEach(function (item) {
		if (item.hasOwnProperty('remove')) {
			return;
		}
		Object.defineProperty(item, 'remove', {
			configurable: true,
			enumerable: true,
			writable: true,
			value: function remove() {
				this.parentNode.removeChild(this);
			}
		});
	});
})([Element.prototype, CharacterData.prototype, DocumentType.prototype]);

(function () {
  let ls = null;
  try {
    ls = window.localStorage;
  } catch (error) {
    // NOTE: reading the property throws when the storage is disabled
  }

  if (ls == null) {
    console.log('polyfill.js: window.localStorage does not exist, using in-memory polyfill');

    const lsMock = (() => {
      let _data = {};
    
      return {
        getItem(key) {
          return _data[key] || null;
        },
        setItem(key, value) {
          _data[key] = value.toString();
        },
        removeItem(key) {
          delete _data[key];
        },
        clear() {
          _data = {};
        }
      };
    })();

    Object.defineProperty(window, 'localStorage', { value: lsMock });
  }
})();

// Element.prototype.classList
// IE: 10+, FF: 3.6+, multiple arguments and the force argument of toggle: IE none, FF 26+
(function () {
  const root = document.documentElement;

  if (!('classList' in root)) {
    const ClassList = function (element) {
      this.element = element;
    };
    ClassList.prototype.contains = function (name) {
      return (' ' + this.element.className.replace(/\s+/g, ' ') + ' ').indexOf(' ' + name + ' ') !== -1;
    };
    ClassList.prototype.add = function (name) {
      if (!this.contains(name)) {
        this.element.className = (this.element.className + ' ' + name).trim();
      }
    };
    ClassList.prototype.remove = function (name) {
      this.element.className = this.element.className.split(/\s+/).filter((x) => x !== name).join(' ');
    };
    window.DOMTokenList = ClassList;
    Object.defineProperty(Element.prototype, 'classList', {
      configurable: true,
      get: function () {
        return new ClassList(this);
      }
    });
  }

  const test = document.createElement('div');
  test.classList.add('a', 'b');
  if (test.classList.contains('b')) {
    return;
  }

  const proto = DOMTokenList.prototype;
  ['add', 'remove'].forEach(function (method) {
    const native = proto[method];
    proto[method] = function () {
      for (let i = 0; i < arguments.length; i++) {
        native.call(this, arguments[i]);
      }
    };
  });
  proto.toggle = function (name, force) {
    const add = force !== undefined ? !!force : !this.contains(name);
    this[add ? 'add' : 'remove'](name);
    return add;
  };
})();

// HTMLElement.prototype.dataset
// IE: 11, FF: 6+
// NOTE: the attributes are read once, later changes are kept in the object and are not written to the attributes
(function () {
  if ('dataset' in document.documentElement) {
    return;
  }
  Object.defineProperty(Element.prototype, 'dataset', {
    configurable: true,
    get: function () {
      // NOTE: IE 8 copies the property to the clones of the element
      if (this._dataset == null || this._dataset.element !== this) {
        const data = {};
        Array.from(this.attributes).forEach(function (attribute) {
          if (attribute.name.indexOf('data-') === 0) {
            data[attribute.name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = attribute.value;
          }
        });
        this._dataset = { element: this, data: data };
      }
      return this._dataset.data;
    }
  });
})();

// history.replaceState
// IE: 10+, FF: 4+
// NOTE: only the hash can be replaced without reloading the page, '#_' is used as an empty hash, because '#' scrolls to
//       the top of the page
if (!history.replaceState) {
  history.replaceState = function (state, title, url) {
    const hash = url.indexOf('#');
    location.replace(hash !== -1 ? url.slice(hash) : '#_');
  };
}

// window.crypto
// IE: 11 (msCrypto), FF: 21+ (getRandomValues)
if (!window.crypto && window.msCrypto) {
  window.crypto = window.msCrypto;
}

// performance.now
// IE: 10+, FF: 15+
(function (win) {
  const start = Date.now();
  if (!win.performance) {
    win.performance = {};
  }
  if (!win.performance.now) {
    win.performance.now = function () {
      return Date.now() - start;
    };
  }
})(window);

// window.requestAnimationFrame
// IE: 10+, FF: 23+ (4+ mozRequestAnimationFrame)
if (!window.requestAnimationFrame) {
  // NOTE: the timestamp of the prefixed version is not in the time base of performance.now()
  const request_frame = window.mozRequestAnimationFrame || ((callback) => setTimeout(callback, 1000 / 60));
  window.requestAnimationFrame = function (callback) {
    return request_frame.call(window, () => callback(performance.now()));
  };
}

// XMLHttpRequest.prototype.send with a polyfilled URLSearchParams, used by whatwg-fetch
// IE: none, FF: 39+ (native fetch)
if (!window.fetch) {
  const send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.send = function (body) {
    return send.call(this, body instanceof URLSearchParams ? body.toString() : body);
  };
}

// Blob constructor
// IE: 10+, FF: 13+ (6+ MozBlobBuilder)
(function (win) {
  try {
    new Blob(['']);
  } catch (error) {
    const BlobBuilder = win.MozBlobBuilder;
    if (BlobBuilder) {
      const prototype = win.Blob.prototype;
      win.Blob = function Blob(parts, options) {
        const builder = new BlobBuilder();
        (parts || []).forEach((part) => {
          builder.append(part.buffer ? part.buffer.slice(part.byteOffset, part.byteOffset + part.byteLength) : part);
        });
        return builder.getBlob((options && options.type) || '');
      };
      win.Blob.prototype = prototype;

      // NOTE: FF 12 crashes if the response of a blob request is empty, whatwg-fetch uses the text of the response then
      const send = XMLHttpRequest.prototype.send;
      XMLHttpRequest.prototype.send = function (body) {
        if (this.responseType === 'blob') {
          this.responseType = '';
        }
        return send.call(this, body);
      };
    }
  }
})(window);

// HTMLCanvasElement.prototype.toBlob
// IE: none, FF: 19+
(function (win) {
  if (!win.HTMLCanvasElement || HTMLCanvasElement.prototype.toBlob || !win.Uint8Array) {
    return;
  }
  HTMLCanvasElement.prototype.toBlob = function (callback, type, quality) {
    const url = this.toDataURL(type, quality);
    const data = atob(url.slice(url.indexOf(',') + 1));
    const bytes = new Uint8Array(data.length);
    for (let i = 0; i < data.length; i++) {
      bytes[i] = data.charCodeAt(i);
    }
    const blob = new Blob([bytes], { type: url.slice(5, url.indexOf(';')) });
    setTimeout(() => callback(blob), 0);
  };
})(window);

// ImageData constructor
// IE: none, FF: 29+
(function (win) {
  const canvas = document.createElement('canvas');
  if (!canvas.getContext || !win.Uint8ClampedArray) {
    return;
  }
  try {
    new ImageData(1, 1);
  } catch (error) {
    const ctx = canvas.getContext('2d');
    win.ImageData = function ImageData(data, width, height) {
      if (typeof data === 'number') {
        return ctx.createImageData(data, width);
      }
      const image = ctx.createImageData(width, height || data.length / 4 / width);
      image.data.set(data);
      return image;
    };
  }
})(window);

// FormData.prototype.forEach, FormData iterator
// IE: none, FF: 44+
// NOTE: without these the fields of a form cannot be read, so the class is replaced as a whole, it cannot be sent as is
(function (win) {
  if (win.FormData && FormData.prototype.forEach) {
    return;
  }

  const FormDataPolyfill = function (form) {
    this.items = [];
    Array.from(form ? form.elements : []).forEach((element) => {
      if (!element.name || element.disabled || /^(submit|button|reset|image)$/i.test(element.type)) {
        return;
      }
      if (/^(checkbox|radio)$/i.test(element.type) && !element.checked) {
        return;
      }
      if (element.type === 'file') {
        Array.from(element.files || []).forEach((file) => this.append(element.name, file));
      } else if (element.type === 'select-multiple') {
        Array.from(element.options).filter((x) => x.selected).forEach((x) => this.append(element.name, x.value));
      } else if (/^(input|select|textarea)$/i.test(element.nodeName)) {
        this.append(element.name, element.value);
      }
    });
  };
  FormDataPolyfill.prototype.append = function (name, value) {
    this.items.push([name, value]);
  };
  FormDataPolyfill.prototype.forEach = function (callback, this_arg) {
    this.items.forEach((item) => callback.call(this_arg, item[1], item[0], this));
  };
  FormDataPolyfill.prototype[Symbol.iterator] = function () {
    return this.items[Symbol.iterator]();
  };
  win.FormData = FormDataPolyfill;
})(window);

// form attribute of form controls, formaction attribute of submit buttons
// IE: none (form), 10+ (formaction), FF: 4+
(function () {
  const test = document.createElement('input');
  const has_formaction = 'formAction' in test;
  const has_form = (function () {
    const form = document.createElement('form');
    form.id = 'form-attribute-test';
    form.style.display = 'none';
    test.setAttribute('form', form.id);
    document.head.appendChild(form);
    document.head.appendChild(test);
    const supported = test.form === form;
    document.head.removeChild(form);
    document.head.removeChild(test);
    return supported;
  })();
  if (has_form && has_formaction) {
    return;
  }

  // NOTE: on the document, so that the onclick attributes of the buttons run first and can cancel the click
  document.addEventListener('click', function (event) {
    const button = event.target;
    if (event.defaultPrevented || !button || !/^(submit|image)$/i.test(button.type || '')) {
      return;
    }

    const id = button.getAttribute('form');
    const form = typeof id === 'string' ? document.getElementById(id) : button.form;
    if (form == null) {
      return;
    }

    if (!has_formaction && button.getAttribute('formaction')) {
      form.action = button.getAttribute('formaction');
    }

    if (!has_form && typeof id === 'string' && button.form !== form) {
      event.preventDefault();

      // NOTE: the controls outside of the form are sent as hidden fields
      const fields = document.createElement('div');
      fields.style.display = 'none';
      Array.from(document.querySelectorAll('[form="' + id + '"]')).forEach(function (element) {
        const checkable = /^(checkbox|radio)$/i.test(element.type);
        const pressable = /^(submit|image|button|reset)$/i.test(element.type);
        if (!element.name || element.disabled || (checkable && !element.checked) || (pressable && element !== button)) {
          return;
        }
        const field = document.createElement('textarea');
        field.name = element.name;
        field.value = element.value;
        fields.appendChild(field);
      });
      form.appendChild(fields);
      form.submit();
      form.removeChild(fields);
    }
  });
})();

// Pointer events
// IE: 11, FF: 59+
// NOTE: made from the mouse and touch events, only the events and the properties that are used by the mod player and
//       Tegaki are supported
(function (win) {
  if (win.PointerEvent || !document.createEvent || !win.addEventListener) {
    return;
  }

  const MOUSE_ID = 1;
  const TOUCH_ID = 2;
  const TOUCH_MOUSE_DELAY = 1000;
  const captures = {};
  let last_touch = -Infinity;

  const fire = function (type, source, point, id, related) {
    const target = captures[id] || point.target;
    if (target == null || !target.dispatchEvent) {
      return;
    }

    const is_mouse = id === MOUSE_ID;
    const is_pressed = type !== 'pointerup' && type !== 'pointercancel' && (!is_mouse || is_down);
    const event = document.createEvent('MouseEvents');
    event.initMouseEvent(type, true, true, win, 0, point.screenX, point.screenY, point.clientX, point.clientY,
      source.ctrlKey, source.altKey, source.shiftKey, source.metaKey, is_mouse ? source.button : 0, related || null);
    event.pointerId = id;
    event.pointerType = is_mouse ? 'mouse' : 'touch';
    event.isPrimary = true;
    event.pressure = is_pressed ? 0.5 : 0;
    if (!target.dispatchEvent(event)) {
      source.preventDefault();
    }

    if (type === 'pointerup' || type === 'pointercancel') {
      delete captures[id];
    }
  };

  let is_down = false;
  const mouse_types = { mousedown: 'pointerdown', mousemove: 'pointermove', mouseup: 'pointerup', mouseout: 'pointerout' };
  Object.keys(mouse_types).forEach(function (type) {
    win.addEventListener(type, function (event) {
      // NOTE: browsers send mouse events after a touch too
      if (Date.now() - last_touch < TOUCH_MOUSE_DELAY) {
        return;
      }
      if (type === 'mousedown') {
        is_down = true;
      } else if (type === 'mouseup') {
        is_down = false;
      }
      fire(mouse_types[type], event, event, MOUSE_ID, event.relatedTarget);
    }, true);
  });

  const touch_types = { touchstart: 'pointerdown', touchmove: 'pointermove', touchend: 'pointerup', touchcancel: 'pointercancel' };
  Object.keys(touch_types).forEach(function (type) {
    win.addEventListener(type, function (event) {
      last_touch = Date.now();
      Array.from(event.changedTouches).forEach(function (touch) {
        fire(touch_types[type], event, touch, TOUCH_ID + touch.identifier);
      });
    }, true);
  });

  // NOTE: a touch always belongs to the element it started on, the mouse has to be captured
  Element.prototype.setPointerCapture = function (id) {
    captures[id] = this;
  };
  Element.prototype.releasePointerCapture = function (id) {
    delete captures[id];
  };
})(window);
