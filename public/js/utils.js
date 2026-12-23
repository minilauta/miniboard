// Source: https://gist.github.com/0x263b/2bdd90886c2036a1ad5bcf06d6e6fb37
function toHex(input_str) {
  let hash = 0;
  if (input_str.length === 0) return hash;
  for (let i = 0; i < input_str.length; i++) {
    hash = input_str.charCodeAt(i) + ((hash << 5) - hash);
    hash = hash & hash;
  }
  let color = '#';
  for (let i = 0; i < 3; i++) {
    let value = (hash >> (i * 8)) & 255;
    color += ('00' + value.toString(16)).substr(-2);
  }
  return color;
}

function removeTrailingSlash(input_str) {
  return input_str.endsWith('/') ? input_str.slice(0, -1) : input_str;
}

function isVisible(element, threshold, mode) {
  if (element == null) {
    return false;
  }

  threshold = threshold || 0;
  mode = mode || 'visible';

  const rect = element.getBoundingClientRect();
  const viewHeight = Math.max(document.documentElement.clientHeight, window.innerHeight);
  const above = rect.bottom - threshold < 0;
  const below = rect.top - viewHeight + threshold >= 0;

  return mode === 'above' ? above : (mode === 'below' ? below : !above && !below);
}

/**
 * Returns a named file, a Blob with a name in browsers without the File constructor (IE, FF < 28).
 */
function createFile(blob, name) {
  try {
    return new File([blob], name, { type: blob.type });
  } catch (error) {
    blob.name = name;
    return blob;
  }
}

/**
 * Selects files in a file input.
 * NOTE: old browsers cannot set the files of an input (IE, FF < 62), there the files are kept in the custom_files property,
 *       they are included by getFormData() and shown next to the input.
 */
function setInputFiles(input, files) {
  try {
    const data = new DataTransfer();
    files.forEach((file) => data.items.add(file));
    input.files = data.files;
    if (input.files.length === files.length) {
      return;
    }
  } catch (error) {
    // not supported
  }

  if (input.custom_files === undefined) {
    const label = document.createElement('span');
    input.parentNode.insertBefore(label, input.nextSibling);
    input.custom_files_label = label;
    // NOTE: a file selected by the user replaces the files
    input.addEventListener('change', () => {
      input.custom_files = [];
      label.textContent = '';
    });
  }
  input.value = '';
  input.custom_files = files;
  input.custom_files_label.textContent = ' ' + files.map((file) => file.name).join(', ') + ' ';
}

/**
 * Returns the form data of a form, including the files of setInputFiles().
 */
function getFormData(form) {
  const form_data = new FormData(form);
  Array.from(form.querySelectorAll('input[type=file]')).forEach((input) => {
    (input.custom_files || []).forEach((file) => form_data.append(input.name, file, file.name));
  });
  return form_data;
}

/**
 * Encodes form data as a single application/octet-stream body instead of multipart/form-data,
 * see src/core/binary_form.php for the layout.
 * NOTE: urlencoded fields without files in browsers that cannot send binary data (IE < 10)
 */
function encodeBinaryForm(form_data) {
  const fields = new URLSearchParams();
  const files = [];
  form_data.forEach((value, key) => {
    if (typeof value !== 'string') {
      // NOTE: an empty file input has a file without a name
      if (value.name) {
        files.push(value);
      }
    } else {
      // NOTE: normalize newlines to CRLF like browsers do for regular form submissions
      fields.append(key, value.replace(/\r\n|\r|\n/g, '\r\n'));
    }
  });

  if (!window.Blob) {
    return fields;
  }

  const header = new Blob([JSON.stringify({
    fields: fields.toString(),
    files: files.map((file) => ({ name: file.name, type: file.type, size: file.size })),
  })]);
  const header_size = new Uint8Array([header.size >>> 24, header.size >>> 16, header.size >>> 8, header.size]);

  return new Blob([header_size.buffer, header, ...files], { type: 'application/octet-stream' });
}

function locationHashClear() {
  if (!location.hash) return;

  history.replaceState(null, '', location.pathname + location.search);
}

// NOTE: document.currentScript is only set at root scope
const SCRIPT_QUERY = document.currentScript != null ?
  document.currentScript.src.replace(/^[^?]*/, '') :
  '';

function loadScript(src) {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = src + SCRIPT_QUERY;
    script.onload = () => resolve(script);
    script.onerror = () => reject(new Error(`failed to load script: ${src}`));
    document.head.appendChild(script);
  });
}

/**
 * Returns a random password of letters and digits, e.g. the delete password of a post made without a password.
 * NOTE: letters and digits only, the password is stored in a cookie, see storage.get_cookie().
 * @param {number} length
 * @returns {string}
 */
function randomPassword(length = 16) {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
  const bytes = new Uint8Array(length);
  window.crypto.getRandomValues(bytes);

  return Array.from(bytes, (b) => chars[b % chars.length]).join('');
}

const utils = {
  toHex,
  removeTrailingSlash,
  isVisible,
  createFile,
  setInputFiles,
  getFormData,
  encodeBinaryForm,
  locationHashClear,
  loadScript,
  randomPassword,
};

export default utils;
