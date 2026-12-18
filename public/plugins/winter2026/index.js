(function() {
    let cursor = null;
    const GRAPHICS_S = 2;
    const CURSOR_V = 250;
    const LEMMINGS_MAX = 20;
    const lemmings = [];
    let LEMMING_ID = 0;
    let TILES_N = 0;
    const ACTIONS = ['ohno', 'block'];
    let TIME = 0.0;

    function create_cursor(container) {
        let img = document.createElement('img');
        img.width = 0;
        img.height = 0;
        img.style.imageRendering = 'pixelated';
        img.style.width = '100%';
        img.style.height = '100%';

        let div = document.createElement('div');
        div.style.position = 'absolute';
        div.style.width = '0px';
        div.style.height = '0px';
        div.style.bottom = 'auto';
        div.style.right = 'auto';
        div.style.zIndex = '1';

        div.appendChild(img);

        cursor = {
            s: 'normal',
            x: Math.random() * window.innerWidth,
            y: Math.random() * window.innerHeight,
            vx: 0,
            vy: 0,
            t: 0,
            ht: 0,
            lemming: null,
            div: div,
            img: img,
            cnt: container,
        }
        container.appendChild(cursor.div);
    }

    function spawn_lemming(container) {
        if (lemmings.length >= LEMMINGS_MAX) return;

        const elements = Array.from(document.querySelectorAll('.banner > a > img,.post-catalog,.reply-container,.box-title'));
        const target = elements[Math.floor(Math.random() * elements.length)];

        if (target != null) {
            const target_rect = target.getBoundingClientRect();

            let img = document.createElement('img');
            img.width = 0;
            img.height = 0;
            img.style.imageRendering = 'pixelated';
            img.style.width = '100%';
            img.style.height = '100%';

            let div = document.createElement('div');
            div.style.position = 'absolute';
            div.style.width = '0px';
            div.style.height = '0px';
            div.style.bottom = 'auto';
            div.style.right = 'auto';

            div.appendChild(img);

            const lemming = {
                id: LEMMING_ID++,
                s: 'walk',
                d: Math.random() > 0.5 ? 'right' : 'left',
                x: Math.random() * target_rect.width,
                y: GRAPHICS_S * -10,
                tx: target_rect.left + window.scrollX,
                ty: target_rect.top + window.scrollY,
                tw: target_rect.width,
                th: target_rect.height,
                r: Math.random() * Math.PI,
                t: 0.0,
                l: 10 + Math.random() * 25,
                target: target,
                div: div,
                img: img,
                cnt: container,
            };
            lemmings.push(lemming);
            container.appendChild(lemming.div);
        }
    }

    function spawn_tile(container, x, y) {
        let img = document.createElement('img');
        img.src = '/plugins/winter2026/tile.png';
        img.width = 4;
        img.height = 1;
        img.style.imageRendering = 'pixelated';
        img.style.width = '100%';
        img.style.height = '100%';

        let div = document.createElement('div');
        div.style.position = 'absolute';
        div.style.width = (GRAPHICS_S * 4) + 'px';
        div.style.height = (GRAPHICS_S * 1) + 'px';
        div.style.top = y + 'px';
        div.style.left = x + 'px';
        div.style.bottom = 'auto';
        div.style.right = 'auto';

        div.appendChild(img);
        TILES_N++;
        container.appendChild(div);
    }

    function target_cursor(cursor, lemmings_n) {
        if (cursor.lemming) return;

        const lemming = lemmings[Math.floor(Math.random() * lemmings_n)];
        if (!lemming) return;
        cursor.lemming = lemming;
    }

    function update_cursor(cursor) {
        if (!cursor.lemming) return;
        else if (!['deleted', 'openchute', 'fallchute'].includes(cursor.lemming.s)) {
            const lx = cursor.lemming.tx + cursor.lemming.x - GRAPHICS_S * 3;
            const ly = cursor.lemming.ty + cursor.lemming.y - GRAPHICS_S * 2;
            let tx = lx - cursor.x;
            let ty = ly - cursor.y;
            const tm = Math.sqrt(tx * tx + ty * ty);
            // 'random' mouse jitter
            tx += Math.random() * tm * Math.cos(cursor.t);
            ty += Math.random() * tm * Math.sin(cursor.t);
            const txn = tx / tm;
            const tyn = ty / tm;

            const cv = GRAPHICS_S * CURSOR_V;
            cursor.vx += 0.05 * (cv * txn - cursor.vx);
            cursor.vy += 0.05 * (cv * tyn - cursor.vy);
            cursor.x += cursor.vx * 1.0 / 60.0;
            cursor.y += cursor.vy * 1.0 / 60.0;

            if (tm <= 16) {
                cursor.s = 'hover';
            } else {
                cursor.s = 'normal';
            }

            switch (cursor.s) {
                case 'normal': {
                    cursor.ht = 0;
                } break;
                case 'hover': {
                    cursor.ht += 1.0 / 60;

                    if (cursor.ht > 1.0) {
                        switch (cursor.lemming.s) {
                            case 'fall': {
                                cursor.lemming.s = 'openchute';
                                cursor.lemming.t = 0;
                                cursor.lemming = null;
                                cursor.s = 'normal';
                            } break;
                            case 'openchute':
                            case 'fallchute': break;
                            default: {
                                cursor.lemming.s = ACTIONS[Math.floor(Math.random() * ACTIONS.length)];
                                if (cursor.lemming.s === 'build') {
                                    cursor.lemming.y -= GRAPHICS_S * 3;
                                }
                                cursor.lemming.t = 0;
                            } break;
                        }
                        cursor.lemming = null;
                        cursor.s = 'normal';
                    }
                } break;
            }
        } else {
            cursor.lemming = null;
        }

        cursor.t += 1.0 / 60;
    }

    function update_lemming(lemming, index, array) {
        const target_rect = lemming.target.getBoundingClientRect();

        switch (lemming.s) {
            case 'walk': {
                lemming.tx = target_rect.left + window.scrollX;
                lemming.ty = target_rect.top + window.scrollY;
                lemming.tw = target_rect.width;
                lemming.th = target_rect.height;

                // turn around on blocker
                let dx = 99999999;
                lemmings
                    .filter((x) => x.s === 'block' && x.id !== lemming.id && x.target === lemming.target)
                    .forEach((x) => { const tmp = (lemming.x - x.x) - GRAPHICS_S * 2.5; if (Math.abs(dx) > Math.abs(tmp)) { dx = tmp; } });
                if (Math.abs(dx) < GRAPHICS_S * 4) {
                    lemming.d = dx < 0 ? 'left' : 'right';
                }

                if (lemming.d === 'right') {
                    lemming.x += GRAPHICS_S * 0.125;
                    if (lemming.x > lemming.tw) {
                        if (Math.random() > 0.25) lemming.s = 'openchute';
                        else lemming.s = 'fall';
                    }
                } else {
                    lemming.x -= GRAPHICS_S * 0.125;
                    if (lemming.x < GRAPHICS_S * -6) {
                        if (Math.random() > 0.25) lemming.s = 'openchute';
                        else lemming.s = 'fall';
                    }
                }
            } break;
            case 'openchute': {
                if (lemming.y > 0) lemming.s = 'fallchute';
                lemming.y += GRAPHICS_S * 0.125;
            } break;
            case 'fallchute': {
                lemming.t += 1.0 / 60;
                if (lemming.y > 0) {
                    lemming.x += Math.cos(lemming.r + TIME) * 0.5;
                }
                lemming.y += GRAPHICS_S * 0.25;
                if (lemming.t > lemming.l ||
                    (lemming.ty + lemming.y + GRAPHICS_S * 10) >= document.body.scrollHeight + 32 ||
                    (lemming.tx + lemming.x + GRAPHICS_S * 6) >= document.body.scrollWidth + 32 ||
                    (lemming.tx + lemming.x) <= -32
                ) {
                    lemming.s = 'deleted';
                    lemming.cnt.removeChild(lemming.div);
                    array.splice(index, 1);
                }
            } break;
            case 'fall': {
                lemming.t += 1.0 / 60;
                lemming.y += GRAPHICS_S * 0.5;
                if (lemming.t > lemming.l ||
                    (lemming.ty + lemming.y + GRAPHICS_S * 10) >= document.body.scrollHeight + 32 ||
                    (lemming.tx + lemming.x + GRAPHICS_S * 6) >= document.body.scrollWidth + 32 ||
                    (lemming.tx + lemming.x) <= -32
                ) {
                    lemming.s = 'deleted';
                    lemming.cnt.removeChild(lemming.div);
                    array.splice(index, 1);
                }
            } break;
            case 'ohno': {
                lemming.t += 1.0 / 60;
                if (lemming.t > 1) {
                    lemming.s = 'explode';
                }
            } break;
            case 'explode': {
                lemming.t += 1.0 / 60;
                if (lemming.t > 1.2) {
                    lemming.s = 'deleted';
                    lemming.cnt.removeChild(lemming.div);
                    array.splice(index, 1);
                }
            } break;
            case 'block': {
                lemming.tx = target_rect.left + window.scrollX;
                lemming.ty = target_rect.top + window.scrollY;
                lemming.tw = target_rect.width;
                lemming.th = target_rect.height;

                if (lemming.d === 'right') {
                    if (lemming.x > lemming.tw) {
                        lemming.s = 'fall';
                    }
                } else {
                    if (lemming.x < GRAPHICS_S * -6) {
                        lemming.s = 'fall';
                    }
                }
            } break;
            case 'build': {
                lemming.t += 1;
                if (Math.floor(lemming.t) % 120 === 0) {
                    spawn_tile(lemming.cnt, lemming.tx + lemming.x, lemming.ty + lemming.y + GRAPHICS_S * 7);
                    lemming.x -= GRAPHICS_S * (lemming.d === 'left' ? 2 : -2);
                    lemming.y -= GRAPHICS_S * 1;
                }
                if (lemming.t >= 1200) {
                    lemming.s = 'fall';
                    lemming.t = 0;
                }
            } break;
        }
    }

    function set_sprite(obj, sprite, w, h, s) {
        let changed = false;
        if (!obj.img.src.endsWith(sprite)) {
            obj.img.src = '/plugins/winter2026/' + sprite;
            changed = true;
        }
        if (obj.d === 'left' && !obj.img.style.transform) {
            obj.img.style.transform = 'scaleX(-1)';
            changed = true;
        } else if (obj.d === 'right' && obj.img.style.transform) {
            obj.img.style.transform = '';
            changed = true;
        }
        if (changed) {
            obj.img.width = w;
            obj.img.height = h;
            obj.div.style.width = (s * w) + 'px';
            obj.div.style.height = (s * h) + 'px';
        }
    }

    function draw_lemming(lemming, index, array) {
        switch (lemming.s) {
            case 'walk': {
                set_sprite(lemming, 'lemmingwalk.gif', 6, 10, GRAPHICS_S);
            } break;
            case 'openchute': {
                set_sprite(lemming, 'lemmingopenchute.gif', 9, 15, GRAPHICS_S);
            } break;
            case 'fallchute': {
                set_sprite(lemming, 'lemmingfallchute.gif', 9, 16, GRAPHICS_S);
            } break;
            case 'fall': {
                set_sprite(lemming, 'lemmingfall.gif', 6, 10, GRAPHICS_S);
            } break;
            case 'ohno': {
                set_sprite(lemming, 'lemmingohno.gif', 8, 10, GRAPHICS_S);
            } break;
            case 'explode': {
                set_sprite(lemming, 'lemmingexplode.gif', 8, 10, GRAPHICS_S);
            } break;
            case 'block': {
                set_sprite(lemming, 'lemmingblock.gif', 10, 10, GRAPHICS_S);
            } break;
            case 'build': {
                set_sprite(lemming, 'lemmingbuild.gif', 9, 13, GRAPHICS_S);
            } break;
        }

        lemming.div.style.top = lemming.ty + lemming.y + 'px';
        lemming.div.style.left = lemming.tx + lemming.x + 'px';
    }

    function draw_cursor(cursor) {
        switch (cursor.s) {
            case 'normal': {
                set_sprite(cursor, 'cursor1.png', 14, 14, GRAPHICS_S);
            } break;
            case 'hover': {
                set_sprite(cursor, 'cursor2.png', 14, 14, GRAPHICS_S);
            } break;
        }

        cursor.div.style.top = cursor.y + 'px';
        cursor.div.style.left = cursor.x + 'px';
    }

    document.addEventListener('DOMContentLoaded', function(event) {
        const container = document.createElement('div');
        container.id = 'winter2026';
        container.style.pointerEvents = 'none';
        container.style.position = 'absolute';
        container.style.top = '0px';
        container.style.left = '0px';
        container.style.width = '100%';
        container.style.height = document.body.scrollHeight + 'px';
        container.style.overflow = 'hidden';
        document.body.appendChild(container);

        create_cursor(container);

        window.addEventListener('resize', (e) => {
            container.style.height = document.body.scrollHeight + 'px';
        });
        setInterval(() => {
            if (document.hidden) return;
            spawn_lemming(container);
        }, 1000);
        setInterval(() => {
            if (document.hidden) return;
            lemmings.forEach(update_lemming);
            lemmings.forEach(draw_lemming);
            if (cursor) {
                target_cursor(cursor, lemmings.length);
                update_cursor(cursor);
                draw_cursor(cursor);
            }
            TIME += 1.0 / 60;
        }, 16);
    });
})();
