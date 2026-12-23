/**
 * The DOM and event APIs that IE 9 has and IE 8 does not, polyfill.js and the rest of the frontend build on these.
 * Only IE 8 loads this file, before bundle.js, see src/common/templates/scripts.phtml.
 *
 * NOTE: IE 6-7 cannot be supported like this, they do not expose the prototypes of the DOM objects.
 */
import 'core-js/es/array';
import 'core-js/es/date';
import 'core-js/es/function';
import 'core-js/es/object';
import 'core-js/es/string';

// NOTE: not an import, the interop of a default import needs getters, IE 8 only has them on DOM objects
const Sizzle = require('sizzle');

const root = document.documentElement;
const proto = Element.prototype;

function define_getters(object, properties) {
  Object.keys(properties).forEach((name) => {
    // NOTE: IE 8 throws if a getter is enumerable
    Object.defineProperty(object, name, { configurable: true, get: properties[name].get || properties[name], set: properties[name].set });
  });
}

// NOTE: the promises of core-js append a script to the html element, IE 8 stops loading the page if that is done before the
//       page has been parsed (KB927917), inserting it as the first child works
root.appendChild = (node) => root.insertBefore(node, root.firstChild);

// HTML5 elements are only parsed and styled after they have been created once
['audio', 'figure', 'mark', 'video'].forEach((name) => document.createElement(name));

document.head = document.getElementsByTagName('head')[0];

// DOM interfaces
window.HTMLElement = window.HTMLElement || Element;
window.Document = window.Document || HTMLDocument;
window.CharacterData = window.CharacterData || Text;
window.DocumentFragment = window.DocumentFragment || function DocumentFragment() {};
window.DocumentType = window.DocumentType || function DocumentType() {};
[Element, HTMLFormElement, Document, CharacterData].forEach((constructor) => {
  constructor.prototype.hasOwnProperty = Object.prototype.hasOwnProperty;
});

// element traversal and text
function skip_to_element(node, direction) {
  while (node != null && node.nodeType !== 1) {
    node = node[direction];
  }
  return node;
}

define_getters(proto, {
  firstElementChild: function () { return skip_to_element(this.firstChild, 'nextSibling'); },
  lastElementChild: function () { return skip_to_element(this.lastChild, 'previousSibling'); },
  nextElementSibling: function () { return skip_to_element(this.nextSibling, 'nextSibling'); },
  previousElementSibling: function () { return skip_to_element(this.previousSibling, 'previousSibling'); },
  textContent: {
    get: function () { return this.innerText; },
    set: function (text) {
      // NOTE: innerText does not work for all elements, e.g. option
      while (this.firstChild) {
        this.removeChild(this.firstChild);
      }
      this.appendChild(document.createTextNode(text));
    },
  },
});

// selectors, arrays are returned instead of node lists
// NOTE: the native version only knows the CSS 2.1 selectors and throws if there are others
Sizzle.support.qsa = false;
[proto, HTMLDocument.prototype].forEach((object) => {
  const native_select = object.querySelectorAll;
  object.querySelectorAll = function (selector) {
    try {
      return Array.from(native_select.call(this, selector));
    } catch (error) {
      return Sizzle(selector, this);
    }
  };
  object.querySelector = function (selector) {
    return this.querySelectorAll(selector)[0] || null;
  };
  object.getElementsByClassName = function (names) {
    return this.querySelectorAll(names.trim().replace(/^|\s+/g, '.'));
  };
});
proto.matches = function (selector) {
  return Sizzle.matchesSelector(this, selector);
};

// viewport
define_getters(window, {
  innerWidth: () => root.clientWidth,
  innerHeight: () => root.clientHeight,
  pageXOffset: () => root.scrollLeft,
  pageYOffset: () => root.scrollTop,
});

const get_rect = proto.getBoundingClientRect;
proto.getBoundingClientRect = function () {
  const rect = get_rect.call(this);
  return {
    left: rect.left,
    top: rect.top,
    right: rect.right,
    bottom: rect.bottom,
    width: rect.right - rect.left,
    height: rect.bottom - rect.top,
  };
};

// NOTE: throws if there is an options object
const scroll_into_view = proto.scrollIntoView;
proto.scrollIntoView = function (options) {
  scroll_into_view.call(this, options !== false);
};

// events
function get_handlers(target, type) {
  // NOTE: clones get the properties of the original element
  if (target._events == null || target._events.id !== target.uniqueID && target.nodeType === 1) {
    target._events = { id: target.nodeType === 1 ? target.uniqueID : null, types: {} };
  }
  const types = target._events.types;
  types[type] = types[type] || { listeners: [], native_type: null, handler: null };
  return types[type];
}

function dispatch(target, type, event) {
  event.target = event.srcElement || target;
  event.currentTarget = target;
  event.relatedTarget = event.fromElement === event.srcElement ? event.toElement : event.fromElement;
  event.defaultPrevented = event.returnValue === false;
  event.preventDefault = () => {
    event.returnValue = false;
    event.defaultPrevented = true;
  };
  event.stopPropagation = () => {
    event.cancelBubble = true;
  };
  get_handlers(target, type).listeners.slice().forEach((listener) => listener.call(target, event));
}

function on_ready(callback) {
  if (document.readyState === 'complete') {
    callback();
    return;
  }
  // NOTE: throws until the document has been parsed
  try {
    root.doScroll('left');
  } catch (error) {
    setTimeout(() => on_ready(callback), 10);
    return;
  }
  callback();
}

function add_listener(type, listener) {
  const target = this;
  const handlers = get_handlers(target, type);
  if (handlers.listeners.indexOf(listener) !== -1) {
    return;
  }
  handlers.listeners.push(listener);
  if (handlers.handler != null) {
    return;
  }

  handlers.native_type = 'on' + type;
  handlers.handler = () => dispatch(target, type, window.event);
  if (type === 'DOMContentLoaded') {
    on_ready(() => dispatch(target, type, document.createEventObject()));
    return;
  } else if (type === 'input') {
    handlers.native_type = 'onpropertychange';
    handlers.handler = () => {
      // NOTE: also fires when a script sets the value
      if (window.event.propertyName === 'value' && document.activeElement === target) {
        dispatch(target, type, window.event);
      }
    };
  } else if (type === 'change' && /^(checkbox|radio)$/i.test(target.type)) {
    // NOTE: the change event is not fired before the focus moves
    handlers.native_type = 'onclick';
  }
  target.attachEvent(handlers.native_type, handlers.handler);
}

function remove_listener(type, listener) {
  const listeners = get_handlers(this, type).listeners;
  const index = listeners.indexOf(listener);
  if (index !== -1) {
    listeners.splice(index, 1);
  }
}

[proto, document, window].forEach((object) => {
  object.addEventListener = add_listener;
  object.removeEventListener = remove_listener;
});

// clones must not have the event handlers of the original elements
const clone_node = proto.cloneNode;
proto.cloneNode = function (deep) {
  const clone = clone_node.call(this, !!deep);
  const originals = [this].concat(deep ? Array.from(this.getElementsByTagName('*')) : []);
  const clones = [clone].concat(deep ? Array.from(clone.getElementsByTagName('*')) : []);
  originals.forEach((original, i) => {
    const types = original._events != null ? original._events.types : {};
    Object.keys(types).forEach((type) => {
      clones[i].detachEvent(types[type].native_type, types[type].handler);
    });
  });
  return clone;
};

// XMLHttpRequest: state constants, load and error events
const NativeXMLHttpRequest = window.XMLHttpRequest;
const XMLHttpRequestPolyfill = function () {
  const xhr = new NativeXMLHttpRequest();
  this.xhr = xhr;
  this.readyState = 0;
  this.status = 0;
  this.statusText = '';
  this.responseText = '';

  xhr.onreadystatechange = () => {
    this.readyState = xhr.readyState;
    if (xhr.readyState === 4) {
      // NOTE: 1223 is a 204 response, throws if the request was aborted
      try {
        this.status = xhr.status === 1223 ? 204 : xhr.status;
        this.statusText = xhr.statusText;
        this.responseText = xhr.responseText;
      } catch (error) {
        this.status = 0;
      }
    }
    if (this.onreadystatechange) {
      this.onreadystatechange();
    }
    if (xhr.readyState === 4) {
      const callback = this.status > 0 ? this.onload : this.onerror;
      if (callback) {
        callback.call(this);
      }
    }
  };
};
XMLHttpRequestPolyfill.DONE = 4;
['open', 'send', 'abort', 'setRequestHeader', 'getResponseHeader', 'getAllResponseHeaders'].forEach((method) => {
  XMLHttpRequestPolyfill.prototype[method] = function () {
    const args = arguments;
    // NOTE: the native methods do not have apply()
    return args.length > 2 ? this.xhr[method](args[0], args[1], args[2]) :
      args.length > 1 ? this.xhr[method](args[0], args[1]) :
      args.length > 0 ? this.xhr[method](args[0]) : this.xhr[method]();
  };
});
window.XMLHttpRequest = XMLHttpRequestPolyfill;
