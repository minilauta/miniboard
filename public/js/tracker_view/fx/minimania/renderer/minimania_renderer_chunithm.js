import minimania_renderer from './minimania_renderer';

// NOTE: the field lies on the ground and recedes into the distance, the distance along it is 0 at the judgment line
//       and 1 at the far end where the notes appear, the field continues past the judgment line to the bottom
const FAR_Y = 0.14;
const JUDGE_Y = 0.84;
const FIELD_WIDTH = 0.96;
const FIELD_ASPECT = 1.5;
// NOTE: the width of the far end relative to the judgment line
const FAR_SCALE = 0.36;
const PERSPECTIVE = 1 / FAR_SCALE - 1;
const FIELD_DARKEN = 0.2;
const FIELD_TINT = 0x50459b;
const FIELD_TINT_ALPHA = 0.3;
const RAIL_WIDTH = 2;
const RAIL_NEAR = 0x887ecb;
const RAIL_FAR = 0x50459b;
const DIVIDER_COLOR = 0x626262;
const DIVIDER_ALPHA = 0.8;
const BEAT_COLOR = 0x626262;
const MEASURE_COLOR = 0xadadad;
const BEAT_ALPHA = 0.5;
// NOTE: the rows of the judgment line from top to bottom, it glows more on the beats
const JUDGE_LINE = [0xcb7e75, 0xffffff, 0x9f4e44];
const JUDGE_GLOW = 0xcb7e75;
const JUDGE_GLOW_ROWS = 3;
const JUDGE_GLOW_IDLE = 0.15;
const JUDGE_GLOW_BEAT = 0.45;

// NOTE: the height of a note is relative to the height of the screen and shrinks with the width of the field
const NOTE_HEIGHT = 0.03;
const NOTE_HEIGHT_MIN = 2;
const NOTE_INSET = 0.05;
// NOTE: the notes fade in over this part of the distance at the far end
const NOTE_FADE = 0.15;
const NOTE_COLORS = {
  tap: { edge: 0xffffff, top: 0xcb7e75, body: 0x9f4e44, bottom: 0x6d5412 },
  chord: { edge: 0xffffff, top: 0xffffff, body: 0xc9d487, bottom: 0xa1683c },
  missed: { edge: 0x898989, top: 0x898989, body: 0x626262, bottom: 0x626262 },
};

const PRESS_COLOR = 0x6abfc6;
const PRESS_ALPHA = 0.35;
const PRESS_DEPTH = 0.3;
const HIT_TIME = 0.25;
const PILLAR_DEPTH = 0.5;
const PILLAR_ALPHA = 0.5;
// NOTE: the size of the burst is relative to the width of a lane
const BURST_FROM = 0.25;
const BURST_TO = 0.5;
const BURST_SQUASH = 0.5;
const BURST_CORE_TIME = 0.4;
const BURST_SPARKS = 6;
const BURST_SPARK_LENGTH = 0.15;
const POPUP_TIME = 0.5;
const POPUP_Y = 0.07;
const POPUP_RISE = 0.04;

const FONT_LARGE = 1 / 9;
const FONT_SMALL = 1 / 20;
const FONT_POPUP = 1 / 22;
const FONT_MIN = 8;
const COMBO_MIN = 4;
const COMBO_Y = 0.34;
const COMBO_ALPHA = 0.8;
const READY_TIME = 1.5;
const HUD_COLORS = [0xffffff, 0xffffff, 0xc9d487, 0xc9d487, 0xcb7e75];
const COMBO_COLORS = [0xffffff, 0xffffff, 0xffffff, 0xadadad, 0xadadad];
const JUDGMENT_COLORS = {
  PERFECT: { text: [0xffffff, 0xffffff, 0xc9d487, 0xc9d487, 0xa1683c], glow: 0xc9d487 },
  GREAT: { text: [0xffffff, 0xcb7e75, 0xcb7e75, 0x9f4e44], glow: 0xcb7e75 },
  GOOD: { text: [0xffffff, 0x9ae29b, 0x9ae29b, 0x5cab5e], glow: 0x9ae29b },
  BAD: { text: [0xadadad, 0x898989, 0x898989, 0x626262], glow: 0x898989 },
  MISS: { text: [0xadadad, 0x898989, 0x626262, 0x626262], glow: null },
};

// NOTE: the sound of the notes
const TAP_FILE = '/static/minimania/chunithm_tap.mp3';
const TAP_VOLUME = 0.2;

function clamp(x, min, max) {
  return x < min ? min : x > max ? max : x;
}

function mix(a, b, t) {
  const r = ((a >> 16) & 0xff) + (((b >> 16) & 0xff) - ((a >> 16) & 0xff)) * t;
  const g = ((a >> 8) & 0xff) + (((b >> 8) & 0xff) - ((a >> 8) & 0xff)) * t;
  const bl = (a & 0xff) + ((b & 0xff) - (a & 0xff)) * t;
  return (Math.round(r) << 16) | (Math.round(g) << 8) | Math.round(bl);
}

// NOTE: the row functions paint the pixels x0..x1-1 of the row y, the pixels are clamped to 0..255 when written
function each_pixel(surface, y, x0, x1, paint) {
  if (y < 0 || y >= surface.height) {
    return;
  }
  const w = surface.width;
  const start = Math.max(0, Math.round(x0));
  const end = Math.min(w, Math.round(x1));
  for (let i = (y * w + start) * 4, last = (y * w + end) * 4; i < last; i += 4) {
    paint(surface.pixels, i);
  }
}

function fill_row(surface, y, x0, x1, c) {
  const r = (c >> 16) & 0xff;
  const g = (c >> 8) & 0xff;
  const b = c & 0xff;
  each_pixel(surface, y, x0, x1, (p, i) => {
    p[i] = r;
    p[i + 1] = g;
    p[i + 2] = b;
  });
}

function blend_row(surface, y, x0, x1, c, a) {
  if (a >= 1) {
    fill_row(surface, y, x0, x1, c);
    return;
  }
  if (a <= 0) {
    return;
  }
  const r = (c >> 16) & 0xff;
  const g = (c >> 8) & 0xff;
  const b = c & 0xff;
  each_pixel(surface, y, x0, x1, (p, i) => {
    p[i] += (r - p[i]) * a;
    p[i + 1] += (g - p[i + 1]) * a;
    p[i + 2] += (b - p[i + 2]) * a;
  });
}

// NOTE: adds light, for the glows
function add_row(surface, y, x0, x1, c, a) {
  if (a <= 0) {
    return;
  }
  const r = ((c >> 16) & 0xff) * a;
  const g = ((c >> 8) & 0xff) * a;
  const b = (c & 0xff) * a;
  each_pixel(surface, y, x0, x1, (p, i) => {
    p[i] += r;
    p[i + 1] += g;
    p[i + 2] += b;
  });
}

function darken_row(surface, y, x0, x1, f) {
  each_pixel(surface, y, x0, x1, (p, i) => {
    p[i] *= f;
    p[i + 1] *= f;
    p[i + 2] *= f;
  });
}

function blend_line(surface, x0, y0, x1, y1, c, a) {
  x0 = Math.round(x0);
  y0 = Math.round(y0);
  x1 = Math.round(x1);
  y1 = Math.round(y1);
  const dx = Math.abs(x1 - x0);
  const dy = -Math.abs(y1 - y0);
  const sx = x0 < x1 ? 1 : -1;
  const sy = y0 < y1 ? 1 : -1;
  let err = dx + dy;
  for (;;) {
    blend_row(surface, y0, x0, x0 + 1, c, a);
    if (x0 === x1 && y0 === y1) {
      return;
    }
    const e2 = 2 * err;
    if (e2 >= dy) {
      err += dy;
      x0 += sx;
    }
    if (e2 <= dx) {
      err += dx;
      y0 += sy;
    }
  }
}

// NOTE: like surface.text, but see-through and without the shadow
function blend_text(surface, text, x, y, size, colors, a) {
  const font = surface.font(size);
  const row_colors = surface.gradient(font, colors);
  const chars = Array.from(text);
  let x0 = Math.round(x - chars.length * font.width / 2);
  for (const char of chars) {
    const mask = font.glyph(char);
    for (let gy = 0; mask != null && gy < font.height; gy++) {
      for (let gx = 0; gx < font.width; gx++) {
        if (mask[gy * font.width + gx]) {
          blend_row(surface, y + gy, x0 + gx, x0 + gx + 1, row_colors[gy], a);
        }
      }
    }
    x0 += font.width;
  }
}

// returns the projection of the field onto a surface of the size w * h
function field_geometry(w, h) {
  const judge = h * JUDGE_Y;
  const far = h * FAR_Y;
  // NOTE: the rows of the field converge to the horizon, which is above the far end
  const horizon = (far - FAR_SCALE * judge) / (1 - FAR_SCALE);
  const geometry = {
    w,
    h,
    cx: w / 2,
    judge,
    far,
    horizon,
    half: Math.min(w * FIELD_WIDTH, h * FIELD_ASPECT) / 2,
    // the scale of the field at the screen row y, 1 at the judgment line
    scale_at: (y) => (y - horizon) / (judge - horizon),
    // the screen row of a distance along the field
    y_of: (d) => horizon + (judge - horizon) / (1 + PERSPECTIVE * d),
    // the screen column of a position across the field, 0..1, at a scale
    x_of: (u, s) => w / 2 + (u - 0.5) * 2 * geometry.half * s,
  };
  geometry.distance_at = (y) => (1 / geometry.scale_at(y) - 1) / PERSPECTIVE;
  return geometry;
}

// NOTE: the notes scroll down a field that recedes into the distance, in the style of chunithm, which is played with
//       a ground slider, each lane is a column of the slider
function create(options) {
  const lanes = options.lanes;
  let geometry = null;

  // calls paint(y, x0, x1, d) for the rows of a lane between two distances, d is the distance of the row
  const each_lane_row = (lane, near, far, paint) => {
    const g = geometry;
    const top = Math.max(0, Math.floor(g.y_of(far)));
    const bottom = near <= g.distance_at(g.h) ? g.h : Math.min(g.h, Math.ceil(g.y_of(near)));
    for (let y = top; y < bottom; y++) {
      const s = g.scale_at(y + 0.5);
      paint(y, Math.round(g.x_of(lane / lanes, s)) + 1, Math.round(g.x_of((lane + 1) / lanes, s)), (1 / s - 1) / PERSPECTIVE);
    }
  };

  const draw_field = (surface) => {
    const g = geometry;
    for (let y = Math.max(0, Math.floor(g.far)); y < g.h; y++) {
      const s = g.scale_at(y + 0.5);
      const near = clamp(1 - (1 / s - 1) / PERSPECTIVE, 0, 1);
      const x0 = Math.round(g.x_of(0, s));
      const x1 = Math.round(g.x_of(1, s));
      darken_row(surface, y, x0, x1, FIELD_DARKEN);
      add_row(surface, y, x0, x1, FIELD_TINT, FIELD_TINT_ALPHA * near);
      for (let lane = 1; lane < lanes; lane++) {
        const x = Math.round(g.x_of(lane / lanes, s));
        blend_row(surface, y, x, x + 1, DIVIDER_COLOR, DIVIDER_ALPHA * (0.3 + 0.7 * near));
      }
      const rail = Math.max(1, Math.round(RAIL_WIDTH * s));
      const rail_color = mix(RAIL_FAR, RAIL_NEAR, near);
      blend_row(surface, y, x0 - rail, x0, rail_color, 0.4 + 0.6 * near);
      blend_row(surface, y, x1, x1 + rail, rail_color, 0.4 + 0.6 * near);
    }
  };

  const draw_beats = (surface, state) => {
    const g = geometry;
    const bottom = g.distance_at(g.h);
    for (const beat of state.beats) {
      const d = (beat.time - state.now) / state.scroll;
      if (d > 1 || d < bottom) {
        continue;
      }
      const y = Math.floor(g.y_of(d));
      const s = g.scale_at(y + 0.5);
      const alpha = BEAT_ALPHA * clamp((1 - d) / NOTE_FADE, 0, 1);
      blend_row(surface, y, g.x_of(0, s), g.x_of(1, s), beat.measure ? MEASURE_COLOR : BEAT_COLOR, alpha);
    }
  };

  // NOTE: the held lanes light up like the cells of the slider, the hit lanes send a pillar of light up the field
  const draw_lane_lights = (surface, state) => {
    for (let lane = 0; lane < lanes; lane++) {
      if (state.pressed[lane]) {
        each_lane_row(lane, -Infinity, PRESS_DEPTH, (y, x0, x1, d) => {
          add_row(surface, y, x0, x1, PRESS_COLOR, PRESS_ALPHA * clamp(1 - d / PRESS_DEPTH, 0, 1));
        });
      }
      const judged = state.lane_judgments[lane];
      const age = judged != null ? state.now - judged.time : Infinity;
      if (age < HIT_TIME && !judged.judgment.miss) {
        const fade = 1 - age / HIT_TIME;
        each_lane_row(lane, 0, PILLAR_DEPTH, (y, x0, x1, d) => {
          add_row(surface, y, x0, x1, JUDGMENT_COLORS[judged.judgment.name].glow, PILLAR_ALPHA * fade * (1 - d / PILLAR_DEPTH));
        });
      }
    }
  };

  const draw_judge_line = (surface, state) => {
    const g = geometry;
    const center = Math.floor(g.judge);
    const glow = state.beat ? JUDGE_GLOW_BEAT : JUDGE_GLOW_IDLE;
    const row = (y) => {
      const s = g.scale_at(y + 0.5);
      return [g.x_of(0, s), g.x_of(1, s)];
    };
    for (let i = 1; i <= JUDGE_GLOW_ROWS; i++) {
      const alpha = glow * (1 - i / (JUDGE_GLOW_ROWS + 1));
      const above = row(center - 1 - i);
      const below = row(center + 1 + i);
      add_row(surface, center - 1 - i, above[0], above[1], JUDGE_GLOW, alpha);
      add_row(surface, center + 1 + i, below[0], below[1], JUDGE_GLOW, alpha);
    }
    for (let i = 0; i < JUDGE_LINE.length; i++) {
      const y = center - 1 + i;
      const span = row(y);
      fill_row(surface, y, span[0], span[1], JUDGE_LINE[i]);
    }
  };

  const draw_note = (surface, note, d, alpha) => {
    const g = geometry;
    const colors = note.judgment != null ? NOTE_COLORS.missed : note.chord > 1 ? NOTE_COLORS.chord : NOTE_COLORS.tap;
    const center = g.y_of(d);
    const height = Math.max(NOTE_HEIGHT_MIN, Math.round(g.h * NOTE_HEIGHT / (1 + PERSPECTIVE * d)));
    const top = Math.round(center - height / 2);
    const u0 = (note.lane + NOTE_INSET) / lanes;
    const u1 = (note.lane + 1 - NOTE_INSET) / lanes;
    for (let i = 0; i < height; i++) {
      const y = top + i;
      const s = g.scale_at(y + 0.5);
      const x0 = Math.round(g.x_of(u0, s));
      const x1 = Math.round(g.x_of(u1, s));
      const c = i === 0 ? colors.top : i === height - 1 ? colors.bottom : colors.body;
      blend_row(surface, y, x0 + 1, x1 - 1, c, alpha);
      blend_row(surface, y, x0, x0 + 1, colors.edge, alpha);
      blend_row(surface, y, x1 - 1, x1, colors.edge, alpha);
    }
  };

  const draw_notes = (surface, state) => {
    const g = geometry;
    // NOTE: from the far end to the near end, so that the nearer notes are drawn on top
    for (let i = state.notes.length - 1; i >= 0; i--) {
      const note = state.notes[i];
      if (note.judgment != null && !note.judgment.miss) {
        continue;
      }
      const d = (note.time - state.now) / state.scroll;
      // NOTE: the projection flips behind the viewer, the notes are off the bottom long before that
      if (d > 1 || 1 + PERSPECTIVE * d <= 0 || g.y_of(d) - g.h * NOTE_HEIGHT > g.h) {
        continue;
      }
      draw_note(surface, note, d, clamp((1 - d) / NOTE_FADE, 0, 1));
    }
  };

  const draw_bursts = (surface, state) => {
    const g = geometry;
    const lane_width = 2 * g.half / lanes;
    for (let lane = 0; lane < lanes; lane++) {
      const judged = state.lane_judgments[lane];
      const age = judged != null ? state.now - judged.time : Infinity;
      if (age >= HIT_TIME || judged.judgment.miss) {
        continue;
      }
      const p = age / HIT_TIME;
      const glow = JUDGMENT_COLORS[judged.judgment.name].glow;
      const cx = g.x_of((lane + 0.5) / lanes, 1);
      const cy = Math.floor(g.judge);
      const r = lane_width * (BURST_FROM + (BURST_TO - BURST_FROM) * (1 - (1 - p) * (1 - p)));

      // NOTE: a flash at the start, a hexagon that spreads out and sparks that fly away
      if (p < BURST_CORE_TIME) {
        const core = 1 - p / BURST_CORE_TIME;
        const ry = Math.round(r * BURST_SQUASH);
        for (let dy = -ry; dy <= ry; dy++) {
          const rx = r * (1 - Math.abs(dy) / (ry + 1));
          add_row(surface, cy + dy, Math.round(cx - rx), Math.round(cx + rx), glow, core * 0.8);
        }
      }
      for (let i = 0; i < 6; i++) {
        const a0 = i / 6 * Math.PI * 2;
        const a1 = (i + 1) / 6 * Math.PI * 2;
        blend_line(surface, cx + Math.cos(a0) * r, cy + Math.sin(a0) * r * BURST_SQUASH, cx + Math.cos(a1) * r, cy + Math.sin(a1) * r * BURST_SQUASH, glow, 1 - p);
      }
      for (let i = 0; i < BURST_SPARKS; i++) {
        const a = (i + 0.5) / BURST_SPARKS * Math.PI * 2;
        const from = r * 1.1;
        const to = from + lane_width * BURST_SPARK_LENGTH;
        blend_line(surface, cx + Math.cos(a) * from, cy + Math.sin(a) * from * BURST_SQUASH, cx + Math.cos(a) * to, cy + Math.sin(a) * to * BURST_SQUASH, 0xffffff, 1 - p);
      }
    }
  };

  // NOTE: the judgments pop up over their lanes and rise
  const draw_popups = (surface, state) => {
    const g = geometry;
    const size = Math.max(FONT_MIN, Math.round(g.h * FONT_POPUP));
    for (let lane = 0; lane < lanes; lane++) {
      const judged = state.lane_judgments[lane];
      const age = judged != null ? state.now - judged.time : Infinity;
      if (age >= POPUP_TIME) {
        continue;
      }
      const rise = Math.min(1, age / POPUP_TIME * 2) * g.h * POPUP_RISE;
      const y = Math.round(g.judge - g.h * POPUP_Y - surface.text_height(size) - rise);
      surface.text(judged.judgment.name, g.x_of((lane + 0.5) / lanes, 1), y, size, JUDGMENT_COLORS[judged.judgment.name].text, 'center');
    }
  };

  const draw = (surface, state) => {
    const w = surface.width;
    const h = surface.height;
    if (geometry == null || geometry.w !== w || geometry.h !== h) {
      geometry = field_geometry(w, h);
    }
    const large = Math.max(FONT_MIN, Math.round(h * FONT_LARGE));
    const small = Math.max(FONT_MIN, Math.round(h * FONT_SMALL));
    const combo_y = Math.round(h * COMBO_Y);

    draw_field(surface);
    draw_beats(surface, state);
    draw_lane_lights(surface, state);
    // NOTE: the combo is behind the notes
    if (state.combo >= COMBO_MIN) {
      blend_text(surface, state.combo.toString(), geometry.cx, combo_y, large, COMBO_COLORS, COMBO_ALPHA);
      blend_text(surface, 'COMBO', geometry.cx, combo_y + surface.text_height(large), small, COMBO_COLORS, COMBO_ALPHA);
    }
    draw_judge_line(surface, state);
    draw_notes(surface, state);
    draw_bursts(surface, state);
    draw_popups(surface, state);

    const judged = state.judgment != null && state.now - state.judgment.time < POPUP_TIME;
    if (!judged && state.now - state.started < READY_TIME) {
      surface.text('READY', geometry.cx, combo_y, large, HUD_COLORS, 'center');
    }
    // NOTE: the HUD is on the left, the buttons of the tracker view are on the top right
    surface.text(state.difficulty, 2, 1, small, HUD_COLORS, 'left');
    surface.text(state.score.toFixed(2) + '%', 2, 1 + surface.text_height(small), small, HUD_COLORS, 'left');
    if (state.message != null) {
      surface.text(state.message, geometry.cx, 1, small, HUD_COLORS, 'center');
    }
  };

  // NOTE: the lanes are columns as wide as the lanes at the judgment line, the edges go to the outer lanes
  const lane_at = (x) => {
    if (geometry == null) {
      return Math.floor(x * lanes);
    }
    return Math.floor((x * geometry.w - (geometry.cx - geometry.half)) / (2 * geometry.half) * lanes);
  };

  return { draw, lane_at };
}

export default minimania_renderer.define({
  name: 'chunithm',
  label: 'CHUNITHM',
  sound: { label: 'TAP SOUND', create: (context) => minimania_renderer.load_sound(context, TAP_FILE, TAP_VOLUME) },
  create,
});
