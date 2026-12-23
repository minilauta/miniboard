/**
 * DataView for FF 12-14, these versions have all of the other typed arrays.
 *
 * NOTE: core-js replaces the native typed arrays with emulated ones if there is no DataView, and those cannot be used with
 *       the APIs of the browser (Blob, canvas, audio). For that reason this is loaded before everything else, see
 *       webpack.config.js, and the constructors are read from win: babel would import the typed arrays of core-js to
 *       this file otherwise.
 */
(function (win) {
  if (win.DataView || !win.ArrayBuffer) {
    return;
  }

  const Bytes = win.Uint8Array;
  const IS_LITTLE_ENDIAN = new Bytes(new win.Uint16Array([1]).buffer)[0] === 1;

  const View = function (buffer, offset, length) {
    this.buffer = buffer;
    this.byteOffset = offset || 0;
    this.byteLength = length !== undefined ? length : buffer.byteLength - this.byteOffset;
  };

  ['Int8', 'Uint8', 'Int16', 'Uint16', 'Int32', 'Uint32', 'Float32', 'Float64'].forEach(function (type) {
    const Numbers = win[type + 'Array'];
    const size = Numbers.BYTES_PER_ELEMENT;

    // copies the bytes of a number, the typed arrays use the byte order of the platform
    const copy = function (source, target, is_little_endian) {
      for (let i = 0; i < size; i++) {
        target[i] = source[!!is_little_endian === IS_LITTLE_ENDIAN ? i : size - 1 - i];
      }
    };

    View.prototype['get' + type] = function (offset, is_little_endian) {
      const number = new Numbers(1);
      copy(new Bytes(this.buffer, this.byteOffset + offset, size), new Bytes(number.buffer), is_little_endian);
      return number[0];
    };
    View.prototype['set' + type] = function (offset, value, is_little_endian) {
      const number = new Numbers([value]);
      copy(new Bytes(number.buffer), new Bytes(this.buffer, this.byteOffset + offset, size), is_little_endian);
    };
  });

  win.DataView = View;
})(window);
