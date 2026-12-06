// NOTE: a renderer draws the minimania game and gives it the sound of the notes, the game only keeps the state
//       and a renderer only draws it, a renderer is defined in its own minimania_renderer_<name>.js file as:
//
//   export default minimania_renderer.define({
//     name: 'example',      // used in error messages and to remember the chosen renderer
//     label: 'EXAMPLE',     // shown when the renderer is switched to
//     sound: {              // optional, the sound that the game plays on the notes while the note sound is on
//       label: 'EXAMPLE',   // shown when the note sound is toggled
//       create(context) {}, // returns an AudioBuffer for the AudioContext context, or a promise of one, e.g. for
//                           // a sound that is loaded from a file, the notes are silent until it is ready
//     },
//     create(options) {     // options is { lanes }
//       return {
//         draw(surface, state) {}, // required, called every frame
//         lane_at(x, y) {},        // the lane under a pointer, x and y are 0..1, the game clamps it to the lanes,
//                                  // splits the canvas evenly into the lanes by default
//         destroy() {},            // the renderer was switched away from or the game was closed
//       };
//     },
//   });
//
// the hooks that are left out do nothing, the state belongs to the game and must not be changed, it is:
//
//   now            the audio time that is being heard, in seconds, the other times are in the same time base
//   started        the time when the game or the difficulty was started, null until the song plays
//   lanes          the number of lanes
//   difficulty     the name of the difficulty
//   scroll         the seconds from a note appearing to it reaching the judgment line, the notes are placed
//                  this far ahead, so a renderer has to show all of it or the notes pop up mid-way
//   notes          [{ time, lane, quant, chord, judgment }] ordered by time, quant is 0 for a quarter note,
//                  1 for an eighth note and 2 for a sixteenth note, chord is the number of notes on the same
//                  row, judgment is null until the note is hit or missed, hit notes are kept for a while
//   beats          [{ time, measure }] the rows on a beat, measure is true for the first beat of a measure
//   beat           true while the playing row is on a beat
//   pressed        [boolean] for each lane, true while it is held down
//   lane_judgments [{ judgment, time } or null] for each lane, its latest judgment
//   judgment       { judgment, time } or null, the latest judgment of any lane
//   combo          the number of notes in a row that were hit well enough to keep the combo
//   score          the percentage of the maximum points of the judged notes, 0..100
//   message        a short text to show, e.g. after toggling an option, or null
//
// a judgment is { name, miss }, the name is PERFECT, GREAT, GOOD, BAD or MISS, from the best to the worst,
// and miss is true for MISS
//
// load_sound(context, url, volume) loads a sound file for sound.create, see below
// NOTE: the quiet start of a loaded sound is cut, relative to its peak, so that it starts on the note
const SOUND_SILENCE = 0.01;

function noop() {}

// returns a promise of the sound file at url as an AudioBuffer, without its quiet start and with its peak at volume,
// e.g. 0.5, so that the sounds of the renderers are about as loud
function load_sound(context, url, volume) {
  return fetch(url)
    .then((response) => {
      if (!response.ok) {
        throw new Error(url + ': ' + response.status);
      }
      return response.arrayBuffer();
    })
    // NOTE: the callbacks of decodeAudioData also work in the browsers where it does not return a promise
    .then((data) => new Promise((resolve, reject) => context.decodeAudioData(data, resolve, reject)))
    .then((decoded) => {
      const channels = [];
      let peak = 0;
      for (let c = 0; c < decoded.numberOfChannels; c++) {
        const data = decoded.getChannelData(c);
        channels.push(data);
        for (let i = 0; i < data.length; i++) {
          peak = Math.max(peak, Math.abs(data[i]));
        }
      }
      // NOTE: e.g. the encoder delay of mp3 files, which some browsers keep
      let start = decoded.length;
      for (const data of channels) {
        for (let i = 0; i < start; i++) {
          if (Math.abs(data[i]) >= peak * SOUND_SILENCE) {
            start = i;
            break;
          }
        }
      }

      const length = Math.max(1, decoded.length - start);
      const buffer = context.createBuffer(channels.length, length, decoded.sampleRate);
      channels.forEach((data, c) => {
        const out = buffer.getChannelData(c);
        for (let i = 0; i < length; i++) {
          out[i] = peak > 0 ? data[start + i] * volume / peak : 0;
        }
      });
      return buffer;
    });
}

function define(spec) {
  if (typeof spec.create !== 'function') {
    throw new Error('minimania: renderer ' + spec.name + ' has no create function');
  }
  if (spec.sound != null && typeof spec.sound.create !== 'function') {
    throw new Error('minimania: renderer ' + spec.name + ' has a sound without a create function');
  }

  return {
    name: spec.name,
    label: spec.label || spec.name.toUpperCase(),
    sound: spec.sound != null ? { label: spec.sound.label || 'SOUND', create: spec.sound.create } : null,
    create: (options) => {
      const instance = spec.create(options);
      if (instance == null || typeof instance.draw !== 'function') {
        throw new Error('minimania: renderer ' + spec.name + ' has no draw function');
      }
      return Object.assign({
        lane_at: (x) => Math.floor(x * options.lanes),
        destroy: noop,
      }, instance);
    },
  };
}

const minimania_renderer = {
  define,
  load_sound,
};

export default minimania_renderer;
