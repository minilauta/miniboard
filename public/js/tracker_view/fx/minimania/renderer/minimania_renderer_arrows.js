import minimania_renderer from './minimania_renderer';

const LANE_SIZE = 0.12;
const FIELD_WIDTH = 0.9;
const ARROW_PADDING = 2;
const ARROW_SIZE_MIN = 6;
const RECEPTOR_Y = 0.08;
const JUDGMENT_Y = 0.42;
const FONT_LARGE = 1 / 12;
const FONT_SMALL = 1 / 20;
const FONT_MIN = 8;
const COMBO_MIN = 4;
const READY_TIME = 1.5;
const JUDGMENT_TIME = 0.6;
const JUDGMENT_BOUNCE = 0.08;
const FLASH_TIME = 0.15;
const FLASH_SPREAD = 0.3;

const JUDGMENT_COLORS = {
  PERFECT: { text: [0xffffff, 0xffffff, 0x6abfc6, 0x6abfc6, 0x887ecb], fill: [0xffffff, 0x6abfc6, 0x887ecb] },
  GREAT: { text: [0xffffff, 0x9ae29b, 0x9ae29b, 0x5cab5e], fill: [0xffffff, 0x9ae29b, 0x5cab5e] },
  GOOD: { text: [0xffffff, 0xc9d487, 0xc9d487, 0xa1683c], fill: [0xffffff, 0xc9d487, 0xa1683c] },
  BAD: { text: [0xadadad, 0x898989, 0x898989, 0x626262], fill: [0xadadad, 0x898989, 0x626262] },
  MISS: { text: [0xcb7e75, 0x9f4e44, 0x9f4e44, 0x6d5412], fill: null },
};
const NOTE_OUTLINE = 0x000000;
const NOTE_FILLS = [
  [0xcb7e75, 0x9f4e44, 0x6d5412], // quarter notes, red
  [0x6abfc6, 0x887ecb, 0x50459b], // eighth notes, blue
  [0xffffff, 0xc9d487, 0xa1683c], // sixteenth notes, yellow
];
const MISSED_FILL = [0x898989, 0x626262, 0x626262];
const RECEPTOR_IDLE = 0x626262;
const RECEPTOR_BEAT = 0xadadad;
const RECEPTOR_PRESSED = 0xffffff;
const RECEPTOR_PRESSED_FILL = [0x898989, 0x626262, 0x626262];
const RECEPTOR_FLASH = 0xffffff;
const HUD_COLORS = [0xffffff, 0xffffff, 0xc9d487, 0xc9d487, 0xcb7e75];
const CLAP_VOLUME = 0.5;
const CLAP_LENGTH = 0.14;
const CLAP_BURSTS = 3;
const CLAP_BURST_GAP = 0.005;
const CLAP_BURST_DECAY = 0.002;
const CLAP_TAIL_DECAY = 0.022;
const CLAP_FADE = 0.01;
const CLAP_FREQUENCY = 1300;
const CLAP_Q = 1.2;

// returns the pixels of an arrow for each lane as [x, y, kind, band, ...],
// kind is 1 for the outline and 2 for the fill, band splits the fill in three from top to bottom
function arrow_sprites(size) {
  const up = new Uint8Array(size * size);
  const center = (size - 1) / 2;
  const head = Math.max(2, Math.round(size * 0.55));
  const shaft = size * 0.2;
  for (let y = 0; y < size; y++) {
    for (let x = 0; x < size; x++) {
      const dx = Math.abs(x - center);
      up[y * size + x] = (y < head ? dx <= (y + 1.5) / head * size / 2 - 0.5 : dx <= shaft) ? 1 : 0;
    }
  }

  const inside = (x, y) => x >= 0 && x < size && y >= 0 && y < size && up[y * size + x] === 1;
  // NOTE: maps the pixels of the up arrow to the other directions
  const transforms = [
    (x, y) => [y, x],
    (x, y) => [x, size - 1 - y],
    (x, y) => [x, y],
    (x, y) => [size - 1 - y, x],
  ];

  return transforms.map((transform) => {
    const sprite = [];
    for (let y = 0; y < size; y++) {
      for (let x = 0; x < size; x++) {
        if (!inside(x, y)) {
          continue;
        }
        const edge = !inside(x - 1, y) || !inside(x + 1, y) || !inside(x, y - 1) || !inside(x, y + 1);
        const p = transform(x, y);
        sprite.push(p[0], p[1], edge ? 1 : 2, Math.min(2, Math.floor(p[1] * 3 / size)));
      }
    }
    return sprite;
  });
}

// NOTE: fill is null for a hollow arrow
function draw_sprite(surface, sprite, x, y, outline, fill) {
  for (let i = 0; i < sprite.length; i += 4) {
    const c = sprite[i + 2] === 1 ? outline : fill != null ? fill[sprite[i + 3]] : -1;
    if (c >= 0) {
      surface.pixel(x + sprite[i], y + sprite[i + 1], c);
    }
  }
}

function draw_ring(surface, cx, cy, r, c) {
  surface.rect(cx - r, cy - r, r * 2 + 1, 1, c);
  surface.rect(cx - r, cy + r, r * 2 + 1, 1, c);
  surface.rect(cx - r, cy - r, 1, r * 2 + 1, c);
  surface.rect(cx + r, cy - r, 1, r * 2 + 1, c);
}

// NOTE: a hand clap like on the dance games, a few bursts of band-passed noise
function clap_buffer(context) {
  const rate = context.sampleRate;
  const length = Math.round(rate * CLAP_LENGTH);
  const buffer = context.createBuffer(1, length, rate);
  const data = buffer.getChannelData(0);

  // NOTE: a biquad band-pass filter with a peak gain of 0 dB, from the audio eq cookbook
  const w = 2 * Math.PI * CLAP_FREQUENCY / rate;
  const alpha = Math.sin(w) / (2 * CLAP_Q);
  const b0 = alpha / (1 + alpha);
  const a1 = -2 * Math.cos(w) / (1 + alpha);
  const a2 = (1 - alpha) / (1 + alpha);
  let x1 = 0;
  let x2 = 0;
  let y1 = 0;
  let y2 = 0;

  // NOTE: the last burst decays into the tail
  const tail = (CLAP_BURSTS - 1) * CLAP_BURST_GAP;
  let peak = 0;
  for (let i = 0; i < length; i++) {
    const t = i / rate;
    const burst = Math.floor(t / CLAP_BURST_GAP);
    const envelope = burst < CLAP_BURSTS - 1 ? Math.exp(-(t - burst * CLAP_BURST_GAP) / CLAP_BURST_DECAY) : Math.exp(-(t - tail) / CLAP_TAIL_DECAY);
    const fade = Math.min(1, (CLAP_LENGTH - t) / CLAP_FADE);
    const x = (Math.random() * 2 - 1) * envelope * fade;
    const y = b0 * (x - x2) - a1 * y1 - a2 * y2;
    x2 = x1;
    x1 = x;
    y2 = y1;
    y1 = y;
    data[i] = y;
    peak = Math.max(peak, Math.abs(y));
  }

  // NOTE: normalize loudness
  for (let i = 0; i < length && peak > 0; i++) {
    data[i] *= CLAP_VOLUME / peak;
  }
  return buffer;
}

// NOTE: the arrows scroll up to the receptors at the top, like on the dance games
function create() {
  let sprites = null;
  let sprite_size = 0;

  // returns the latest judgment of the lane while it flashes, misses do not flash
  const flash_of = (state, lane) => {
    const judged = state.lane_judgments[lane];
    return judged != null && !judged.judgment.miss && state.now - judged.time < FLASH_TIME ? judged : null;
  };

  const draw = (surface, state) => {
    const w = surface.width;
    const h = surface.height;
    const now = state.now;
    const lanes = state.lanes;
    const lane_width = Math.max(ARROW_SIZE_MIN + ARROW_PADDING * 2, Math.min(Math.round(h * LANE_SIZE), Math.floor(w * FIELD_WIDTH / lanes)));
    const size = lane_width - ARROW_PADDING * 2;
    if (size !== sprite_size) {
      sprites = arrow_sprites(size);
      sprite_size = size;
    }
    const sprite_of = (lane) => sprites[lane % sprites.length];
    const field_x = Math.round((w - lane_width * lanes) / 2);
    const lane_x = (lane) => field_x + lane * lane_width + ARROW_PADDING;
    const receptor_y = Math.round(h * RECEPTOR_Y);
    const speed = (h - receptor_y) / state.scroll;
    const large = Math.max(FONT_MIN, Math.round(h * FONT_LARGE));
    const small = Math.max(FONT_MIN, Math.round(h * FONT_SMALL));

    surface.shade(field_x, 0, lane_width * lanes, h);

    // NOTE: the receptors light up on the beats of the playing row
    for (let lane = 0; lane < lanes; lane++) {
      const flash = flash_of(state, lane);
      if (flash != null) {
        draw_sprite(surface, sprite_of(lane), lane_x(lane), receptor_y, RECEPTOR_FLASH, JUDGMENT_COLORS[flash.judgment.name].fill);
      } else if (state.pressed[lane]) {
        draw_sprite(surface, sprite_of(lane), lane_x(lane), receptor_y, RECEPTOR_PRESSED, RECEPTOR_PRESSED_FILL);
      } else {
        draw_sprite(surface, sprite_of(lane), lane_x(lane), receptor_y, state.beat ? RECEPTOR_BEAT : RECEPTOR_IDLE, null);
      }
    }

    for (const note of state.notes) {
      if (note.judgment != null && !note.judgment.miss) {
        continue;
      }
      const y = Math.round(receptor_y + (note.time - now) * speed);
      if (y > -size && y < h) {
        draw_sprite(surface, sprite_of(note.lane), lane_x(note.lane), y, NOTE_OUTLINE, note.judgment != null ? MISSED_FILL : NOTE_FILLS[note.quant]);
      }
    }

    for (let lane = 0; lane < lanes; lane++) {
      const flash = flash_of(state, lane);
      if (flash != null) {
        const spread = (now - flash.time) / FLASH_TIME * lane_width * FLASH_SPREAD;
        const center = Math.floor((size - 1) / 2);
        draw_ring(surface, lane_x(lane) + center, receptor_y + center, Math.round(size / 2 + 1 + spread), JUDGMENT_COLORS[flash.judgment.name].fill[1]);
      }
    }

    const center_x = field_x + lane_width * lanes / 2;
    const judgment_y = Math.round(h * JUDGMENT_Y);
    const last = state.judgment;
    if (last != null && now - last.time < JUDGMENT_TIME) {
      const bounce = Math.round(Math.max(0, 1 - (now - last.time) / JUDGMENT_BOUNCE) * large / 4);
      surface.text(last.judgment.name, center_x, judgment_y - bounce, large, JUDGMENT_COLORS[last.judgment.name].text, 'center');
    } else if (now - state.started < READY_TIME) {
      surface.text('READY', center_x, judgment_y, large, HUD_COLORS, 'center');
    }
    if (state.combo >= COMBO_MIN) {
      surface.text(state.combo + ' COMBO', center_x, judgment_y + surface.text_height(large), small, HUD_COLORS, 'center');
    }

    const hud_y = h - surface.text_height(small) - 1;
    surface.text(state.difficulty, 2, hud_y, small, HUD_COLORS, 'left');
    surface.text(state.score.toFixed(2) + '%', w - 3, hud_y, small, HUD_COLORS, 'right');
    if (state.message != null) {
      surface.text(state.message, center_x, hud_y, small, HUD_COLORS, 'center');
    }
  };

  return { draw };
}

export default minimania_renderer.define({
  name: 'arrows',
  label: 'ARROWS',
  sound: { label: 'CLAP', create: clap_buffer },
  create,
});
