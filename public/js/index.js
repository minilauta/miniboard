export * from './polyfill';
import 'whatwg-fetch';
import utils from './utils';
import storage from './storage';
import ui_window from './ui_window';
import gallery from './gallery';
import tracker_view from './tracker_view/tracker_view';
import t, { available_languages, current_lang } from './i18n';

// ruffle player
window.RufflePlayer = window.RufflePlayer || {};
window.RufflePlayer.config = {
  // Options affecting the whole page
  'publicPath': undefined,
  'polyfills': false,

  // Options affecting files only
  'autoplay': 'on',
  'unmuteOverlay': 'visible',
  'backgroundColor': null,
  'wmode': 'window',
  'letterbox': 'fullscreen',
  'warnOnUnsupportedContent': false,
  'contextMenu': true,
  'showSwfDownload': false,
  'upgradeToHttps': false,
  'maxExecutionDuration': {'secs': 15, 'nanos': 0},
  'logLevel': 'error',
  'base': null,
  'menu': true,
  'salign': '',
  'scale': 'showAll',
  'quality': 'high',
  'preloader': true,
  // NOTE: uploaded SWFs run in the site's origin, network APIs would make requests with the viewer's session
  'allowNetworking': 'none',
};

// app constants
const FILE_EXTS_IMAGE = [
  'png',
  'jpg',
  'jpeg',
  'bmp',
  'gif',
  'webp',
];
const FILE_EXTS_VIDEO = [
  'mp4',
  'webm',
];
const FILE_EXTS_AUDIO = [
  'mp3',
  'wav',
  'ogg',
  'oga',
  'opus',
  'flac',
];
const FILE_EXTS_MOD = [
  'mod',
  'xm',
  'it',
  's3m',
  'med',
];
const HAS_PLACEHOLDER = 'placeholder' in document.createElement('input'); // IE 10+

// app state
var state = {
  mouse_over_post_ref_link: false,
  post_preview_cache: {},
  menubar_detach: true,
  thread_quickreply: true,
  thread_auto_update: {
    enabled: true,
    interval: null,
    post_id_after: 0,
  },
  audio_loop: false,
  video_loop: false,
  audio_autoclose: true,
  video_autoclose: true,
  audio_volume: 0.2,
  video_volume: 0.2,
  swf_volume: 0.2,
  mod_volume: 1.0,
  mod_stereo: 1.0,
  chiptune2js: {
    loaded: null,
    context: null,
    player: null,
  },
};

/**
 * Loads chiptune2.js and libopenmpt on first use, so that the large
 * libopenmpt.wasm is only downloaded when a module file is played.
 * @returns {Promise}
 */
function load_chiptune2js() {
  if (state.chiptune2js.loaded == null) {
    const runtime_initialized = new Promise((resolve, reject) => {
      // NOTE: libopenmpt.js uses window.libopenmpt as its emscripten Module
      window.libopenmpt = {
        onRuntimeInitialized: resolve,
        onAbort: reject,
      };
    });

    state.chiptune2js.loaded = Promise.all([
      utils.loadScript('/dist/chiptune2js/libopenmpt.js'),
      utils.loadScript('/dist/chiptune2js/chiptune2.js'),
      runtime_initialized,
    ]);
  }

  return state.chiptune2js.loaded;
}

/**
 * Tegaki event: Finish drawing image.
 */
async function tegaki_on_done() {
  console.log('tegaki: saving...');
  const supported_exts = document.getElementById('form-post-info-exts')
    ?.textContent
    .split(',')
    .map(x => x.trim().toLowerCase())
    ?? [];
  console.log('tegaki: supported exts: ' + supported_exts);

  const files = [];
  if (window.Tegaki.replayRecorder && supported_exts.includes('tgkr')) {
    const tgk_blob = window.Tegaki.replayRecorder.toBlob();
    files.push(utils.createFile(tgk_blob, 'drawing.tgkr'));
  }
  const png_blob = await new Promise(r => window.Tegaki.flatten().toBlob(r, 'image/png'));
  files.push(utils.createFile(png_blob, 'drawing.png'));

  utils.setInputFiles(select_postform_element('form-file'), files);
}

/**
 * Tegaki event: Cancel drawing image.
 */
function tegaki_on_cancel() {
  console.log('tegaki: cancelling...');
}

/**
 * Utility function, get file info from a post/reply element.
 * @param {*} element 
 * @returns 
 */
function get_finfo(element) {
  if (element == null) {
    return null;
  }

  let file_info = element.getElementsByClassName('file-info');
  file_info = file_info != null && file_info.length > 0 ? file_info[0] : null;
  let file_data = element.getElementsByClassName('file-data');
  file_data = file_data != null && file_data.length > 0 ? file_data[0].innerHTML : null;
  file_data = file_data != null && file_data.length > 0 ? file_data : null;
  let file_href = element.getElementsByClassName('file-thumb-href');
  file_href = file_href != null && file_href.length > 0 ? file_href[0].href : '';
  let file_ext = file_data == null ? file_href.split('.').pop().toLowerCase() : 'embed';

  return {
    file_info,
    file_data,
    file_href,
    file_ext,
  };
}

/**
 * Returns false if the browser has no player for a file type.
 * @param {string} file_ext 
 * @returns {boolean}
 */
function is_playable(file_ext) {
  if (FILE_EXTS_VIDEO.includes(file_ext) || FILE_EXTS_AUDIO.includes(file_ext)) {
    return document.createElement('video').canPlayType != null;
  } else if (FILE_EXTS_MOD.includes(file_ext)) {
    return window.WebAssembly != null && (window.AudioContext || window.webkitAudioContext) != null;
  } else if (file_ext === 'swf') {
    return window.RufflePlayer.newest != null;
  } else if (file_ext === 'tgkr') {
    return is_tegaki_supported();
  }

  return true;
}

/**
 * Returns true if the drawing app has been loaded and works in the browser.
 * @returns {boolean}
 */
function is_tegaki_supported() {
  return window.Tegaki != null && window.Uint8ClampedArray != null && window.Blob != null
    && document.createElement('canvas').getContext != null;
}

/**
 * Event listener: click on post thumbnail anchor.
 * Expands/shrinks the content.
 * @param {*} event 
 */
function listener_post_thumb_link_click(event) {
  // NOTE: otherwise the link opens the file, e.g. with a plugin or an external player
  if (!is_playable(get_finfo(event.currentTarget.parentElement.parentElement).file_ext)) {
    return;
  }

  event.preventDefault();
  event.stopPropagation();

  let event_target = event.target;
  let event_current = event.currentTarget;

  if (event_target.tagName !== 'IMG') {
    return;
  }

  const shrink = function(target, current) {
    const finfo = get_finfo(current.parentElement.parentElement);

    current.firstElementChild.style.display = '';

    switch (finfo.file_ext) {
      case 'mp4':
      case 'webm':
      case 'swf':
        current.parentElement.lastElementChild.remove();
        break;
      case 'mp3':
      case 'wav':
      case 'ogg':
      case 'oga':
      case 'opus':
      case 'flac':
        target.style.minWidth = '';
        current.parentElement.lastElementChild.remove();
        break;
      case 'mod':
      case 'xm':
      case 'it':
      case 's3m':
      case 'med':
        if (state.chiptune2js.player != null) {
          state.chiptune2js.player.stop();
        }

        current.parentElement.lastElementChild.remove();
        break;
      default:
        target.remove();
        break;
    }

    const file_shrink = finfo.file_info.getElementsByClassName('file-shrink-href');
    if (file_shrink.length > 0) {
      file_shrink[0].remove();
    }

    current.setAttribute('expanded', 'false');
  };

  const expand = function(target, current) {
    const finfo = get_finfo(current.parentElement.parentElement);
    
    // expand the selected element
    switch (finfo.file_ext) {
      case 'mp4':
      case 'webm':
        target.style.display = 'none';
        
        let source = document.createElement('source');
        source.src = finfo.file_href;
        let video = document.createElement('video');
        video.addEventListener('click', (event) => {
          event.preventDefault();
          event.stopPropagation();
        });
        video.setAttribute('onloadstart', 'this.volume=' + state.video_volume);
        video.setAttribute('autoplay', 'true');
        video.setAttribute('controls', 'true');
        if (state.video_loop) {
          video.setAttribute('loop', state.video_loop);
        } else if (state.video_autoclose) {
          video.addEventListener('ended', () => {
            shrink(current.lastElementChild, current);
          });
        }
        video.style.maxWidth = '100%';
        video.style.maxHeight = '85vh';
        video.style.height = 'auto';
        video.style.cursor = 'default';
        video.appendChild(source);

        current.parentElement.appendChild(video);
        break;
      case 'mp3':
      case 'wav':
      case 'ogg':
      case 'oga':
      case 'opus':
      case 'flac':
        target.style.minWidth = '270px';  

        let audio = document.createElement('audio');
        audio.addEventListener('click', (event) => {
          event.preventDefault();
          event.stopPropagation();
        });
        audio.src = finfo.file_href;
        audio.setAttribute('onloadstart', 'this.volume=' + state.audio_volume);
        audio.setAttribute('autoplay', 'true');
        audio.setAttribute('controls', 'true');
        if (state.audio_loop) {
          audio.setAttribute('loop', state.audio_loop);
        } else if (state.audio_autoclose) {
          audio.addEventListener('ended', () => {
            shrink(current.lastElementChild, current);
          });
        }
        audio.style.width = target.width + 'px';
        audio.style.cursor = 'default';

        current.parentElement.appendChild(audio);
        break;
      case 'mod':
      case 'xm':
      case 'it':
      case 's3m':
      case 'med':
        let wrapper = document.createElement('div');
        wrapper.addEventListener('click', (event) => {
          event.preventDefault();
          event.stopPropagation();
        });
        wrapper.style.width = target.width + 'px';
        wrapper.style.cursor = 'default';

        if (state.chiptune2js.context == null) {
          const AudioContext = window.AudioContext || window.webkitAudioContext;
          state.chiptune2js.context = new AudioContext();
        }

        load_chiptune2js().then(() => {
          // the module may have been closed while the player was loading
          if (!wrapper.isConnected) {
            return;
          }

          if (state.chiptune2js.player != null) {
            state.chiptune2js.player.stop();
          } else {
            state.chiptune2js.player = new ChiptuneJsPlayer(new ChiptuneJsConfig(
              -1,
              state.mod_stereo * 100.0,
              undefined,
              state.chiptune2js.context
            ));
            state.chiptune2js.player.setVolume(state.mod_volume);
          }

          state.chiptune2js.player.load(finfo.file_href, (data) => {
            // the module may have been closed while the file was loading
            if (!wrapper.isConnected) {
              return;
            }

            state.chiptune2js.player.play(data);

            // NOTE: the tracker view also has the song info and the player controls
            const tracker = tracker_view.create(state.chiptune2js.player, 500, 500);
            wrapper.style.width = tracker.style.width;
            wrapper.style.maxWidth = '100%';
            wrapper.appendChild(tracker);
            target.style.display = 'none';
          });
        }).catch((error) => {
          console.error('chiptune2js: failed to load the player:', error);
        });

        current.parentElement.appendChild(wrapper);
        break;
      case 'swf':
        target.style.display = 'none';

        const ruffle = window.RufflePlayer.newest();
        const player = ruffle.createPlayer();
        const fit_player = (width, height) => {
          player.style.width = `min(${width}px, 85vw, ${85 * width / height}vh)`;
          player.style.height = `min(${height}px, ${85 * height / width}vw, 85vh)`;
        };
        fit_player(550, 400);
        player.addEventListener('loadedmetadata', () => {
          const metadata = player.metadata;
          if (metadata != null && metadata.width > 0 && metadata.height > 0) {
            fit_player(metadata.width, metadata.height);
          }
        });

        // NOTE: the player is placed outside the <a>, because clicks that ruffle
        //       stops from propagating (e.g. in its volume controls) would
        //       otherwise trigger the link's default action and open the file
        current.parentElement.appendChild(player);
        player.load({
          url: finfo.file_href,
          autoplay: 'on',
          allowScriptAccess: false,
          // NOTE: uploaded SWFs run in the site's origin, network APIs would make requests with the viewer's session
          allowNetworking: 'none',
        }).then(() => {
          player.volume = state.swf_volume;
        });
        break;
      case 'embed': {
        target.style.display = 'none';

        let embed = document.createElement('div');
        embed.addEventListener('click', (event) => {
          event.preventDefault();
          event.stopPropagation();
        });
        embed.innerHTML = decodeURIComponent(finfo.file_data);
        // NOTE: cssText ignores unknown units, IE 8 throws if they are set as a property
        embed.style.cssText = 'max-width:100%;max-height:85vh;height:auto;';
        embed.firstElementChild.style.cssText = 'width:854px;height:480px;max-width:100%;';

        current.appendChild(embed);
      } break;
      case 'pdf': {
        target.style.display = 'none';

        let embed = document.createElement('embed');
        embed.type = 'application/pdf';
        embed.src = finfo.file_href;
        embed.style.cssText = 'width:800px;width:85vw;height:600px;height:85vh;';

        current.appendChild(embed);
      } break;
      case 'tgkr': {
        window.Tegaki.open({
          onDone: tegaki_on_done,
          onCancel: tegaki_on_cancel,
          replayMode: true,
          replayURL: finfo.file_href,
        });
      } return; // NOTE: tgkr does not actually embed anything
      default:
        target.style.display = 'none';

        let img = document.createElement('img');
        img.src = finfo.file_href;
        img.style.cssText = 'max-width:100%;max-height:85vh;height:auto;';
        img.loading = 'lazy';

        current.appendChild(img);
        break;
    }

    // shrink specific media elements that were already expanded
    const exp_elements = document.querySelectorAll('[expanded="true"]');
    Array.from(exp_elements).forEach((exp_element) => {
      const shrink_types = ['AUDIO', 'VIDEO', 'RUFFLE-PLAYER', 'DIV'];

      // select the element's container based on file ext
      // NOTE: this is because <video>, <audio>, <ruffle-player> and the mod
      //       player are created inside the parent <div>, because they are
      //       glitchy inside <a>
      const exts_outside_anchor = FILE_EXTS_VIDEO.concat(FILE_EXTS_AUDIO, FILE_EXTS_MOD, ['swf']);
      const exp_finfo = get_finfo(exp_element.parentElement.parentElement);
      const exp_container = exts_outside_anchor.includes(exp_finfo.file_ext) ?
        exp_element.parentElement :
        exp_element;
      const curr_container = exts_outside_anchor.includes(finfo.file_ext) ?
        current.parentElement :
        current;
      
      const exp_node_type = exp_container.lastElementChild.nodeName;
      const curr_node_type = curr_container.lastElementChild.nodeName;

      if (shrink_types.includes(exp_node_type) && shrink_types.includes(curr_node_type)) {
        shrink(exp_element.lastElementChild, exp_element);
      }
    });

    // make expanded element shrinkable via an anchor element
    let anchor = document.createElement('a');
    anchor.href = '';
    anchor.innerHTML = '[-]';
    anchor.classList.add('file-shrink-href')
    anchor.addEventListener('click', function(event) {
      event.preventDefault();
      event.stopPropagation();

      shrink(current.lastElementChild, current);
    });
    finfo.file_info.prepend(anchor);

    current.setAttribute('expanded', 'true');
  };
  
  if (event_current.getAttribute('expanded') !== 'true') {
    expand(event_target, event_current);
  } else {
    shrink(event_target, event_current);
  }
}

/**
 * Event listener: click on dropdown menu button.
 * Opens/closes the menu.
 * @param {*} event 
 */
function listener_dropdown_menu_button_click(event) {
  event.preventDefault();

  let target = event.target;
  let rect = target.getBoundingClientRect();
  let data = target.dataset;

  // open or close the menu
  if (!target.classList.contains('dropdown-toggle-open')) {
    target.classList.add('dropdown-toggle-open');

    switch (data.cmd) {
      case 'post-menu':
        let lis = [];
        let mode_el = document.getElementById('mode');
        if (mode_el != null && mode_el.dataset.mode === 'reply') {
          lis.push({
            type: 'li',
            text: t('menu.quote_text'),
            data: {
              cmd: 'quote_text',
              board_id: data.board_id,
              id: data.id
            }
          }, {
            type: 'li',
            text: t('menu.quote_id'),
            data: {
              cmd: 'quote_id',
              board_id: data.board_id,
              id: data.id
            }
          });
          if (get_file_original(document.getElementById(data.board_id + '-' + data.id)) != null) {
            lis.push({
              type: 'li',
              text: t('menu.quote_file'),
              data: {
                cmd: 'quote_file',
                board_id: data.board_id,
                id: data.id
              }
            });
          }
        }
        lis.push({
          type: 'li',
          text: t('menu.report_post'),
          data: {
            cmd: 'report',
            board_id: data.board_id,
            id: data.id
          }
        });
        if (data.parent_id == null) {
          lis.push({
            type: 'li',
            text: !location.pathname.includes('/hidden/') ? t('menu.hide_thread') : t('menu.unhide_thread'),
            data: {
              cmd: 'hide',
              board_id: data.board_id,
              id: data.id
            }
          });
          let thread_el = document.getElementById('thread_' + data.board_id + '-' + data.id);
          let isPinnedThread = thread_el != null && thread_el.classList.contains('thread-pinned');
          lis.push({
            type: 'li',
            text: isPinnedThread ? t('menu.unpin_thread') : t('menu.pin_thread'),
            data: {
              cmd: 'pin',
              board_id: data.board_id,
              id: data.id
            }
          });
        } else {
          let rc = document.getElementById('rc_' + data.board_id + '-' + data.id);
          let isHidden = rc != null && rc.classList.contains('reply-hidden');
          lis.push({
            type: 'li',
            text: isHidden ? t('menu.unhide_post') : t('menu.hide_post'),
            data: {
              cmd: 'hide',
              board_id: data.board_id,
              id: data.id,
              parent_id: data.parent_id
            }
          });
          let isPinnedReply = rc != null && rc.classList.contains('reply-pinned');
          lis.push({
            type: 'li',
            text: isPinnedReply ? t('menu.unpin_post') : t('menu.pin_post'),
            data: {
              cmd: 'pin',
              board_id: data.board_id,
              id: data.id,
              parent_id: data.parent_id
            }
          });
        }
        let file_info = get_finfo(document.getElementById(data.board_id + '-' + data.id));
        if (file_info != null && file_info.file_ext !== 'embed') {
          lis.push({
            type: 'li',
            text: t('menu.download_original'),
            data: {
              cmd: 'file_download',
              board_id: data.board_id,
              id: data.id
            }
          });
        }
        if (file_info != null && FILE_EXTS_IMAGE.includes(file_info.file_ext)) {
          lis.push({
            type: 'li',
            text: t('menu.tegaki_open'),
            data: {
              cmd: 'tegaki_open',
              cmd_data: {
                url: file_info.file_href,
              },
              board_id: data.board_id,
              id: data.id
            }
          });
        }
        let album_link = document.getElementById('album-' + data.board_id + '-' + data.id);
        if (album_link != null && album_link.textContent.length > 0) {
          lis.push({
            type: 'li',
            text: t('menu.audio_album'),
            data: {
              cmd: 'audio_album',
              cmd_data: {
                url: album_link.textContent,
              },
              board_id: data.board_id,
              id: data.id
            }
          });
        }
        let thumb_img = document.getElementById('thumb-' + data.board_id + '-' + data.id);
        if (thumb_img != null && !thumb_img.src.includes('/static/')) {
          lis.push({
            type: 'li',
            text: t('menu.search_saucenao'),
            data: {
              cmd: 'search_thumb',
              cmd_data: {
                url: 'https://saucenao.com/search.php?url=',
              },
              board_id: data.board_id,
              id: data.id
            }
          }, {
            type: 'li',
            text: t('menu.search_iqdb'),
            data: {
              cmd: 'search_thumb',
              cmd_data: {
                url: 'http://iqdb.org/?url=',
              },
              board_id: data.board_id,
              id: data.id
            }
          }, {
            type: 'li',
            text: t('menu.search_iqdb3d'),
            data: {
              cmd: 'search_thumb',
              cmd_data: {
                url: 'http://3d.iqdb.org/?url=',
              },
              board_id: data.board_id,
              id: data.id
            }
          }, {
            type: 'li',
            text: t('menu.search_ascii2d'),
            data: {
              cmd: 'search_thumb',
              cmd_data: {
                url: 'https://ascii2d.net/search/url/',
              },
              board_id: data.board_id,
              id: data.id
            }
          }, {
            type: 'li',
            text: t('menu.search_tineye'),
            data: {
              cmd: 'search_thumb',
              cmd_data: {
                url: 'https://tineye.com/search?url=',
              },
              board_id: data.board_id,
              id: data.id
            }
          });
        }
        create_dropdown_menu(target, data.board_id, data.parent_id, data.id, rect, lis);
        break;
      default:
        break;
    }
  } else {
    delete_dropdown_menu(data.id);
  }
}

/**
 * Event listener: focus shifts from dropdown menu button.
 * Closes all dropdown menus.
 * @param {*} event 
 */
function listener_dropdown_menu_button_blur(event) {
  event.preventDefault();

  if (event.relatedTarget != null) {
    return;
  }

  // NOTE: old browsers do not set relatedTarget (IE, FF < 48), the menu has to stay open for the click on its items
  let target_related = event.explicitOriginalTarget || document.activeElement;
  if (target_related != null && target_related.nodeType === 3) {
    target_related = target_related.parentNode;
  }
  if (target_related != null && target_related.closest != null && target_related.closest('.dd-menu') != null) {
    return;
  }

  delete_dropdown_menu();
}

/**
 * Event listener: mouse over on post reference link.
 * Opens a preview.
 * @param {*} event 
 */
function listener_post_reference_link_mouseenter(event) {
  event.preventDefault();

  // update state
  state.mouse_over_post_ref_link = true;

  let target = event.target;
  let rect = target.getBoundingClientRect();
  let data = target.dataset;
  
  if (data.board_id == null || data.parent_id == null || data.id == null) {
    return;
  }

  const key = data.board_id + '/' + data.parent_id + '/' + data.id;

  if (state.post_preview_cache[key] == null) {
    let xhr = new XMLHttpRequest();
    xhr.onreadystatechange = function() {
      if (!state.mouse_over_post_ref_link) {
        xhr.abort();
        return;
      }
  
      if (xhr.readyState !== XMLHttpRequest.DONE) {
        return;
      }
      
      state.post_preview_cache[key] = xhr.responseText;
      create_post_preview(target, data.board_id, data.parent_id, data.id, rect, false, xhr.responseText);
    }
    xhr.open('GET', '/' + data.board_id + '/' + data.parent_id + '/' + data.id, true);
    xhr.send();
  } else {
    create_post_preview(target, data.board_id, data.parent_id, data.id, rect, false, state.post_preview_cache[key]);
  }
}

/**
 * Event listener: mouse out from post reference link.
 * Closes all opened previews.
 * @param {*} event 
 */
function listener_post_reference_link_mouseleave(event) {
  event.preventDefault();

  // update state
  state.mouse_over_post_ref_link = false;

  delete_post_previews(event.target);
}

/**
 * Event listener: click anywhere on the document.
 * On mobile, closes post previews when tapping outside a preview or reference link.
 * @param {*} event
 */
function listener_post_preview_dismiss(event) {
  if (window.innerWidth > 767) return;
  if (event.target.closest('.post-preview') || event.target.closest('a.reference') || event.target.closest('a.backreference')) return;
  delete_post_previews(document);
}

/**
 * Event listener: click on post reference link.
 * On mobile, toggles a post preview instead of navigating.
 * @param {*} event
 */
function listener_post_reference_link_click(event) {
  if (window.innerWidth > 767) return;

  event.preventDefault();

  let target = event.currentTarget;
  let data = target.dataset;

  if (data.board_id == null || data.parent_id == null || data.id == null) {
    return;
  }

  // toggle: if preview already open on this link, close it
  let existing = target.querySelector('.post-preview');
  if (existing) {
    state.mouse_over_post_ref_link = false;
    delete_post_previews(target);
    return;
  }

  // close any other open previews
  delete_post_previews(document);

  state.mouse_over_post_ref_link = true;

  let rect = target.getBoundingClientRect();
  const key = data.board_id + '/' + data.parent_id + '/' + data.id;

  if (state.post_preview_cache[key] == null) {
    let xhr = new XMLHttpRequest();
    xhr.onreadystatechange = function() {
      if (xhr.readyState !== XMLHttpRequest.DONE) {
        return;
      }

      state.post_preview_cache[key] = xhr.responseText;
      create_post_preview(target, data.board_id, data.parent_id, data.id, rect, false, xhr.responseText);
      document.addEventListener('click', listener_post_preview_dismiss);
    }
    xhr.open('GET', '/' + data.board_id + '/' + data.parent_id + '/' + data.id, true);
    xhr.send();
  } else {
    create_post_preview(target, data.board_id, data.parent_id, data.id, rect, false, state.post_preview_cache[key]);
    document.addEventListener('click', listener_post_preview_dismiss);
  }
}

/**
 * Creates a mobile-only "#" hash link postfix for a reference/backreference link.
 * Uses the same href as the reference link to scroll via hash navigation.
 * @param {HTMLElement} ref_link - The reference or backreference <a> element.
 */
function create_mobile_ref_hash_link(ref_link) {
  // skip if already has a hash link
  if (ref_link.nextElementSibling && ref_link.nextElementSibling.classList.contains('ref-hash')) {
    return;
  }

  let hash_link = document.createElement('a');
  hash_link.classList.add('ref-hash', 'mobile');
  hash_link.href = ref_link.href;
  hash_link.textContent = '#';

  ref_link.parentNode.insertBefore(hash_link, ref_link.nextSibling);
}

/**
 * Event listener: click on dropdown menu indice.
 * Executes menu action.
 * @param {*} event
 */
 function listener_dropdown_menu_indice(event) {
  event.preventDefault();

  let target = event.target;
  let rect = target.getBoundingClientRect();
  let data = target.dataset;
  let thumb = document.getElementById('thumb-' + data.board_id + '-' + data.id);

  switch (data.cmd) {
    case 'quote_text':
    case 'quote_id':
    case 'quote_file':
      insert_quote_to_message(data.cmd, data.board_id, data.id);
      break;
    case 'report':
      ui_window.open_native('/' + data.board_id + '/' + data.id + '/report', '_blank', 'location=true,status=true,width=480,height=640');
      break;
    case 'hide':
      let xhr = new XMLHttpRequest();
      xhr.onreadystatechange = function() {
        if (xhr.readyState !== XMLHttpRequest.DONE) {
          return;
        }

        if (data.parent_id != null) {
          // reply hide/unhide: toggle stub
          let rc = document.getElementById('rc_' + data.board_id + '-' + data.id);
          if (rc == null) return;
          let isHidden = rc.classList.contains('reply-hidden');
          if (!isHidden) {
            // replace full reply with stub
            rc.classList.add('reply-hidden');
            let post = rc.querySelector('.post.reply');
            let postNumber = post.querySelector('.post-number');
            let postNumberHtml = postNumber ? postNumber.outerHTML + ' ' : '';
            post.className = 'post reply post-stub';
            post.innerHTML =
              '<div class="post-info">' +
                postNumberHtml +
                '<span class="post-id">No.' + data.id + '</span> ' +
                '<span class="post-hidden-label">' + t('post.hidden') + '</span> ' +
                '<a href="#" class="dd-menu-btn" data-board_id="' + data.board_id + '" data-parent_id="' + data.parent_id + '" data-id="' + data.id + '" data-cmd="post-menu">▶</a>' +
              '</div>';
            init_dropdown_menu_buttons(rc);
          } else {
            // unhide: reload page to restore full post
            location.reload();
          }
        } else {
          // thread hide: remove from DOM
          let thread = document.getElementById('thread_' + data.board_id + '-' + data.id);
          if (thread != null) {
            let divider = thread.nextElementSibling;
            if (divider != null && divider.nodeName === 'HR') {
              divider.remove();
            }
            thread.remove();
          }
        }
      };
      xhr.open('POST', '/' + data.board_id + '/' + data.id + '/hide', true);
      let csrf_input = document.querySelector('input[name="csrf_token"]');
      let hide_body = new URLSearchParams();
      if (csrf_input) {
        hide_body.append('csrf_token', csrf_input.value);
      }
      // NOTE: not set by browsers without URLSearchParams
      xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded;charset=UTF-8');
      xhr.send(hide_body.toString());
      break;
    case 'pin':
      let pin_xhr = new XMLHttpRequest();
      pin_xhr.onreadystatechange = function() {
        if (pin_xhr.readyState !== XMLHttpRequest.DONE) {
          return;
        }
        // reload page to reflect new pin order
        location.reload();
      };
      pin_xhr.open('POST', '/' + data.board_id + '/' + data.id + '/pin', true);
      let pin_csrf_input = document.querySelector('input[name="csrf_token"]');
      let pin_body = new URLSearchParams();
      if (pin_csrf_input) {
        pin_body.append('csrf_token', pin_csrf_input.value);
      }
      pin_xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded;charset=UTF-8');
      pin_xhr.send(pin_body.toString());
      break;
    case 'file_download':
      window.location.assign('/' + data.board_id + '/' + data.id + '/download');
      break;
    case 'tegaki_open':
      window.Tegaki.open({
        onDone: tegaki_on_done,
        onCancel: tegaki_on_cancel,
        width: 512,
        height: 512,
        saveReplay: false,
        replayMode: false,
      });
      let img = new Image();
      img.onload = window.Tegaki.onOpenImageLoaded;
      img.onerror = window.Tegaki.onOpenImageError;
      img.src = data.url;
      break;
    case 'audio_album':
      ui_window.open_native(data.url, '_blank');
      break;
    case 'search_thumb':
      if (thumb != null) {
        ui_window.open_native(data.url + thumb.src, '_blank');
      }
      break;
    default:
      console.error('listener_dropdown_menu_indice unhandled cmd: ' + data.cmd);
  }
  
  delete_dropdown_menu(data.id);
}

function select_postform_element(id) {
  return document.getElementById(`form-reply::${id}`) || document.getElementById(`${id}`);
}

/**
 * Creates a new dropdown menu.
 * @param {string} board_id 
 * @param {number} id 
 * @param {Rect} rect 
 * @param {array} indices 
 */
function create_dropdown_menu(target, board_id, parent_id, id, rect, indices) {
  // create container element
  let div = document.createElement('div');
  div.dataset.board_id = board_id;
  div.dataset.parent_id = parent_id;
  div.dataset.id = id;
  div.classList.add('dd-menu');
  div.style.top = (rect.bottom + window.scrollY) + 'px';
  div.style.left = (rect.left + window.scrollX) + 'px';
  div.tabIndex = -1; // blur event hack

  // create list element
  let ul = document.createElement('ul');

  // create menu indice elements
  indices.forEach(indice => {
    switch (indice.type) {
      case 'li':
        let li = document.createElement('li');
        li.dataset.cmd = indice.data.cmd;
        if (indice.data.cmd_data != null) {
          for (const [key, value] of Object.entries(indice.data.cmd_data)) {
            li.dataset[key] = value;
          }
        }
        li.dataset.board_id = indice.data.board_id;
        li.dataset.id = indice.data.id;
        if (indice.data.parent_id != null) {
          li.dataset.parent_id = indice.data.parent_id;
        }
        li.innerHTML = indice.text;
        
        li.addEventListener('click', listener_dropdown_menu_indice);

        // append to list
        ul.appendChild(li);
        break;
    }
  });

  // append list to container
  div.appendChild(ul);

  // append container to body
  // NOTE: figure out why appending to target glitches out
  document.body.appendChild(div);

  // get initial container client rect
  let div_rect = div.getBoundingClientRect();

  // shift container up if overflow-y
  if (div_rect.bottom > window.innerHeight) {
    div.style.top = (rect.top + window.scrollY - div_rect.height) + 'px';
  }

  // shift container left if overflow-x
  div_rect = div.getBoundingClientRect();
  if (div_rect.right > window.innerWidth) {
    div.style.left = (rect.right + window.scrollX - div_rect.width) + 'px';
  }
}

/**
 * Creates a new post preview.
 * @param {string} board_id 
 * @param {number} parent_id 
 * @param {number} id 
 * @param {Rect} rect 
 * @param {array} content 
 */
function create_post_preview(target, board_id, parent_id, id, rect, swap_x, content) {
  // get target bounding client rect
  let target_rect = rect;

  // create container element
  let div = document.createElement('div');
  div.dataset.board_id = board_id;
  div.dataset.parent_id = parent_id;
  div.dataset.id = id;
  div.classList.add('post-preview');
  div.style.left = '0';
  div.style.top = '0';
  div.style.right = 'auto';
  div.style.bottom = 'auto';

  // append post HTML content
  div.innerHTML = content;

  // append container to target element
  target.appendChild(div);

  // get container bounding client rect
  let div_rect = div.getBoundingClientRect();

  // position container in viewport
  div.style.left = target_rect.right + 'px';
  div.style.top = (target_rect.bottom - div_rect.height * 0.5) + 'px';

  // overflow on y-axis: shift container up/down by overflow amount
  div_rect = div.getBoundingClientRect();
  if (div_rect.bottom > window.innerHeight) {
    let overflow_y = div_rect.bottom - window.innerHeight;
    div.style.top = (parseInt(div.style.top, 10) - overflow_y) + 'px';
  } else if (div_rect.top < 0) {
    let overflow_y = div_rect.top;
    div.style.top = (parseInt(div.style.top, 10) - overflow_y) + 'px';
  }

  // overflow on x-axis: shift container left/right by overflow amount
  div_rect = div.getBoundingClientRect();
  if (div_rect.right > window.innerWidth) {
    if (swap_x) {
      div.style.left = 'auto';
      div.style.right = (window.innerWidth - parseInt(target_rect.left, 10)) + 'px';
    } else {
      let overflow_x = div_rect.right - window.innerWidth;
      div.style.left = (parseInt(div.style.left, 10) - overflow_x) + 'px';
    }
  } else if (div_rect.left < 0) {
    let overflow_x = div_rect.left;
    div.style.left = (parseInt(div.style.left, 10) - overflow_x) + 'px';
  }

  // recursively init container post ref link and hashid features
  init_post_reference_links(div);
  init_post_hashid_features(div);
}

/**
 * Deletes an existing dropdown menu by id.
 * @param {number} id 
 */
function delete_dropdown_menu(id) {
  let dd_menus = document.getElementsByClassName('dd-menu');

  Array.from(dd_menus).forEach(element => {
    if (id == null || element.dataset.id === id) {
      element.remove();
    }
  });

  let dd_menu_btns = document.getElementsByClassName('dd-menu-btn');

  Array.from(dd_menu_btns).forEach(element => {
    if (id == null || element.dataset.id === id) {
      element.classList.remove('dropdown-toggle-open');
    }
  });
}

/**
 * Deletes all existing post previews under target element.
 * @param {*} target 
 */
function delete_post_previews(target) {
  if (target == null) {
    target = document;
  }

  let post_previews = target.getElementsByClassName('post-preview');
  Array.from(post_previews).forEach(element => {
    element.remove();
  });

  document.removeEventListener('click', listener_post_preview_dismiss);
}

/**
 * Highlights a post by id.
 * @param {*} id 
 */
function create_post_highlight(id) {
  // cleanup old highlights
  let highlighted_elements = document.getElementsByClassName('highlight');

  Array.from(highlighted_elements).forEach(element => {
    element.classList.remove('highlight');
  });

  // add current highlight
  let post_element = document.getElementById(id);
  
  if (post_element != null && post_element.classList.contains('reply')) {
    post_element.classList.add('highlight');
  }
}

/**
 * Creates a fixed position settings window.
 * @param {*} variables 
 */
function create_settings_window(variables) {
  // NOTE: IE < 10 throws if the type is not supported, the input is a text input then
  const set_input_type = (input, type) => {
    try {
      input.type = type;
    } catch (error) {
      // not supported
    }
  };

  const create_settings_variable = (target, variable) => {
    const var_tr = document.createElement('tr');

    const var_td_label = document.createElement('td');
    var_td_label.className = 'form-label';
    const var_label = document.createElement('label');
    var_label.textContent = variable.name;
    var_td_label.appendChild(var_label);
    var_tr.appendChild(var_td_label);

    const var_td_input = document.createElement('td');
    let var_input = null;
    switch (variable.type) {
      case 'bool':
        var_input = document.createElement('input');
        var_input.type = 'checkbox';
        var_input.checked = storage.get_lsvar_bool(variable.key, variable.def);
        break;
      case 'string':
        var_input = document.createElement('input');
        var_input.type = 'text';
        var_input.value = storage.get_lsvar(variable.key, variable.def);
        break;
      case 'float':
        var_input = document.createElement('input');
        set_input_type(var_input, 'number');
        var_input.min = variable.min;
        var_input.max = variable.max;
        var_input.step = variable.step;
        var_input.value = storage.get_lsvar(variable.key, variable.def);
        break;
      case 'string_multiline':
        var_input = document.createElement('textarea');
        var_input.rows = '4';
        var_input.value = storage.get_lsvar(variable.key, variable.def);
        break;
      case 'float_slider':
        var_input = document.createElement('input');
        set_input_type(var_input, 'range');
        var_input.min = variable.min;
        var_input.max = variable.max;
        var_input.step = variable.step;
        var_input.value = storage.get_lsvar(variable.key, variable.def);
        break;
      case 'select':
        var_input = document.createElement('select');
        variable.options.forEach(opt => {
          const option = document.createElement('option');
          option.value = opt.value;
          option.textContent = opt.label;
          if (opt.value === variable.def) option.selected = true;
          var_input.appendChild(option);
        });
        if (variable.callback != null) {
          variable.callback(var_input);
        }
        break;
      case 'element':
        var_input = document.getElementById(variable.id)?.cloneNode(true);
        if (var_input != null) {
          var_input.id += '_settings_var';
          var_input.style.cssText = '';
          if (variable.callback != null) {
            variable.callback(var_input);
          }
        }
        break;
    }
    if (variable.key != null) {
      var_input.addEventListener('change', (event) => {
        const val_data = variable.type === 'bool' ? event.target.checked : event.target.value;
        storage.set_lsvar(variable.key, val_data);
        if (variable.type === 'bool' || variable.type === 'float_slider') {
          apply_settings();
        }
      });
      if (variable.type !== 'bool') {
        var_input.addEventListener('focusout', (event) => {
            apply_settings();
        });
      }
    }
    var_td_input.appendChild(var_input);
    var_tr.appendChild(var_td_input);

    target.appendChild(var_tr);
  };

  const settings_form = document.createElement('form');
  settings_form.id = 'form-settings';
  settings_form.className = 'form';
  const settings_table = document.createElement('table');
  const settings_tbody = document.createElement('tbody');
  settings_table.appendChild(settings_tbody);
  settings_form.appendChild(settings_table);

  variables.forEach((variable) => {
    create_settings_variable(settings_tbody, variable);
  });
  
  const div_fixed_window = ui_window.open(
    'settingswindow',
    t('settings.title'),
    0,
    0,
    null,
    null,
    true,
    settings_form
  );
  document.body.appendChild(div_fixed_window.element);
  const client_rect = div_fixed_window.element.getBoundingClientRect();
  div_fixed_window.setXY(
    window.innerWidth * 0.5 - client_rect.width * 0.5,
    window.innerHeight * 0.5 - client_rect.height * 0.5
  );
}

function create_quickreply_window(target) {
  // clone the base of postform
  const form_post = document.getElementById('form-post');
  if (form_post == null) {
    return;
  }
  const form_reply = form_post.cloneNode(false);

  // construct replyform
  form_post.querySelectorAll('input,button[id=\'form-draw\']')
    .forEach((x, i) => {
    const form_reply_input = x.cloneNode(x.tagName !== 'INPUT');
    let form_reply_input_container = form_reply_input;
    if (form_reply_input.type === 'checkbox') {
      const form_reply_label = document.createElement('label');
      form_reply_label.textContent = form_reply_input.name;
      form_reply_label.prepend(form_reply_input);
      form_reply_input_container = form_reply_label;
    } else {
      form_reply_input.placeholder = x.name;
      if (!HAS_PLACEHOLDER && ['text', 'password'].includes(x.type)) {
        form_reply.appendChild(document.createTextNode(x.name));
      }
    }
    form_reply.appendChild(form_reply_input_container);
    if (['email', 'capcode', 'submit', 'draw', 'anonfile', 'password'].includes(x.name)) {
      form_reply.appendChild(document.createElement('br'));
    }
  });
  const form_post_captcha = form_post.querySelector('#form-post-captcha');
  if (form_post_captcha != null) {
    form_reply.appendChild(form_post_captcha.cloneNode(false));
  }
  
  const form_post_format_btns = form_post.querySelectorAll('.format-btn');
  form_post_format_btns.forEach((x) => {
    const format_btn = x.cloneNode(true);
    form_reply.appendChild(format_btn);
  });

  form_reply.appendChild(document.createElement('br'));

  const form_post_message = form_post.querySelector('#form-post-message')
  const form_reply_message = form_post_message.cloneNode(false);
  form_reply_message.placeholder = form_reply_message.name;
  ['input', 'change'].forEach((type) => form_reply_message.addEventListener(type, (event) => {
    form_post_message.value = event.target.value;
  }));
  form_reply.appendChild(form_reply_message);

  form_reply.appendChild(document.createElement('br'));

  const form_post_kaomoji = form_post.querySelector('.form-post-kaomoji');
  form_reply.appendChild(form_post_kaomoji.cloneNode(true));

  const div_content = document.createElement('div');
  div_content.appendChild(form_reply);
  const form_reply_ids = div_content.querySelectorAll('[id]');
  form_reply_ids.forEach((x) => x.id = 'form-reply::' + x.id);

  const target_rect = target.getBoundingClientRect();
  const div_fixed_window = ui_window.open(
    'quickreplywindow',
    t('window.quick_reply'),
    target_rect.right,
    target_rect.bottom + 4,
    null,
    null,
    true,
    div_content
  );
  const div_fixed_window_content = div_fixed_window.element.querySelector('.box-content');
  div_fixed_window_content.style.cssText = 'padding: 0;';
  document.body.appendChild(div_fixed_window.element);

  // on mobile, snap to top when user is near the bottom of the page
  if (window.innerWidth <= 767) {
    const updateSnapPosition = () => {
      const nearBottom = (window.innerHeight + window.scrollY) >= (document.body.scrollHeight - window.innerHeight);
      div_fixed_window.element.classList.toggle('snap-top', nearBottom);
    };
    updateSnapPosition();
    const scrollHandler = () => {
      if (!document.body.contains(div_fixed_window.element)) {
        window.removeEventListener('scroll', scrollHandler);
        return;
      }
      updateSnapPosition();
    };
    window.addEventListener('scroll', scrollHandler);
  }

  // shift container up if overflow-y
  let div_rect = div_fixed_window.element.getBoundingClientRect();
  if (div_rect.bottom > window.innerHeight) {
    div_fixed_window.setXY(div_fixed_window.pos.x, div_fixed_window.pos.y - (div_rect.bottom - window.innerHeight));
  }

  // shift container up if overflow-x
  div_rect = div_fixed_window.element.getBoundingClientRect();
  if (div_rect.right > window.innerWidth) {
    div_fixed_window.setXY(div_fixed_window.pos.x - (div_rect.right - window.innerWidth), div_fixed_window.pos.y);
  }
  
  // init features for the new replyform
  console.time('init_postform_features');
  init_postform_features('form-reply\\:\\:');
  console.timeEnd('init_postform_features');

  // init captcha
  if (form_post_captcha != null && window.hcaptcha != null) {
    window.hcaptcha.render('form-reply::form-post-captcha');
  }
}

/**
 * Applies the volume and stereo settings to all currently open media players.
 */
function apply_player_settings() {
  document.querySelectorAll('audio').forEach((audio) => {
    audio.volume = state.audio_volume;
  });
  document.querySelectorAll('video').forEach((video) => {
    video.volume = state.video_volume;
  });
  document.querySelectorAll('ruffle-player').forEach((player) => {
    player.volume = state.swf_volume;
  });
  if (state.chiptune2js.player != null) {
    state.chiptune2js.player.setVolume(state.mod_volume);
    state.chiptune2js.player.setStereoSeparation(state.mod_stereo * 100.0);
  }
}

/**
 * Applies all currently saved settings.
 */
function apply_settings() {
  state.menubar_detach = storage.get_lsvar_bool('menubar_detach', state.menubar_detach);
  state.thread_quickreply = storage.get_lsvar_bool('thread_quickreply', state.thread_quickreply);
  state.thread_auto_update.enabled = storage.get_lsvar_bool('thread_auto_update', state.thread_auto_update.enabled);
  state.audio_loop = storage.get_lsvar_bool('audio_loop', state.audio_loop);
  state.video_loop = storage.get_lsvar_bool('video_loop', state.video_loop);
  state.audio_autoclose = storage.get_lsvar_bool('audio_autoclose', state.audio_autoclose);
  state.video_autoclose = storage.get_lsvar_bool('video_autoclose', state.video_autoclose);
  state.audio_volume = parseFloat(storage.get_lsvar('audio_volume', state.audio_volume));
  state.video_volume = parseFloat(storage.get_lsvar('video_volume', state.video_volume));
  state.swf_volume = parseFloat(storage.get_lsvar('swf_volume', state.swf_volume));
  state.mod_volume = parseFloat(storage.get_lsvar('mod_volume', state.mod_volume));
  state.mod_stereo = parseFloat(storage.get_lsvar('mod_stereo', state.mod_stereo));
  apply_player_settings();
  const css_override = storage.get_lsvar('css_override', '');
  const js_override = storage.get_lsvar('js_override', '');

  if (css_override != null && css_override.length > 0) {
    let style_element = document.getElementById('css_override');
    if (style_element == null) {
      style_element = document.createElement('style');
      style_element.id = 'css_override';
    }
    document.head.appendChild(style_element);
    if (style_element.styleSheet) { // IE < 11
      style_element.styleSheet.cssText = css_override;
    } else {
      style_element.textContent = css_override;
    }
  }

  if (js_override != null && js_override.length > 0) {
    let script_element = document.getElementById('js_override');
    if (script_element == null) {
      script_element = document.createElement('script');
      script_element.id = 'js_override';
    }
    script_element.text = js_override;
    document.head.appendChild(script_element);
  }

  const menubar_element = document.getElementById('menubar');
  if (state.menubar_detach && menubar_element) {
    menubar_element.classList.add('menubar-detached');
    document.body.style.padding = '40px 8px 8px 8px';
  } else if (!state.menubar_detach && menubar_element) {
    menubar_element.classList.remove('menubar-detached');
    document.body.style.padding = '8px 8px 8px 8px';
  }
}

/**
 * Opens the quick reply window and focuses it on target post.
 * @param {*} id 
 * @returns 
 */
function open_quickreply_on_post(id) {
  const post_div = document.querySelector(`.post[id$='-${id}']`);
  if (post_div == null) {
    return;
  }

  const post_target = post_div.querySelector('.post-id');
  if (!utils.isVisible(post_div, 32, 'visible')) {
    post_target.scrollIntoView({
      behavior: 'instant',
      block: 'center',
    });
  }

  const post_form_message = document.getElementById('form-post-message');
  if (utils.isVisible(post_form_message, 32, 'visible')) {
    return;
  }

  const form_reply = document.getElementById('quickreplywindow');
  if (!form_reply) {
    create_quickreply_window(post_target);
  }
}

/**
 * Inserts text to a textarea and moves the cursor after it, a suffix is inserted after the selected text.
 * @param {HTMLTextAreaElement} textarea 
 * @param {string} text 
 * @param {string} suffix 
 */
function insert_at_selection(textarea, text, suffix) {
  const value = textarea.value;
  // NOTE: IE 8 has no selection offsets, the text is added to the end
  const end = textarea.selectionEnd != null ? textarea.selectionEnd : value.length;
  const start = suffix.length > 0 && textarea.selectionStart != null ? textarea.selectionStart : end;

  textarea.value = value.slice(0, start) + text + value.slice(start, end) + suffix + value.slice(end);
  if (textarea.setSelectionRange) {
    textarea.setSelectionRange(start + text.length, start + text.length);
  }
}

/**
 * Insert a post id ref + selected text to the message.
 * @param {*} id 
 * @returns 
 */
function insert_ref_to_message(id) {
  let postform_message = select_postform_element('form-post-message');
  if (postform_message == null) {
    return;
  }

  insert_at_selection(postform_message, '>>' + id + '\n', '');
  const post_div = document.querySelector(`.post[id$='-${id}']`);
  let text_sel = window.getSelection ? window.getSelection() : null;
  if (text_sel != null && text_sel.rangeCount > 0 && post_div != null) {
    text_sel = text_sel.getRangeAt(0);
    let text = text_sel.toString().trim();
    if (text.length > 0 && post_div.contains(text_sel.commonAncestorContainer.parentElement)) {
      text = text
        .split('\n')
        .join('\n>');
      postform_message.value += '>' + text.trim() + '\n';
    }
  }
  postform_message.focus({ preventScroll: true });
}

/**
 * Insert a formatting tag to the message.
 * @param {*} format 
 * @returns 
 */
function insert_format_to_message(format) {
  let postform_message = select_postform_element('form-post-message');

  if (postform_message == null) {
    return;
  }

  insert_at_selection(postform_message, '[' + format + ']', '[/' + format + ']');
  postform_message.focus({ preventScroll: true });
}

function insert_text_to_message(text) {
  let postform_message = select_postform_element('form-post-message');

  if (postform_message == null) {
    return;
  }

  insert_at_selection(postform_message, text, '');
  postform_message.focus({ preventScroll: true });
}

/**
 * Returns the original file name of the file of a post, null if the post has no file (or it is an embed).
 * @param {*} post_el 
 * @returns 
 */
function get_file_original(post_el) {
  const file_info = get_finfo(post_el);
  if (file_info == null || file_info.file_info == null || file_info.file_ext === 'embed') {
    return null;
  }

  const file_original = file_info.file_info.dataset.file_original;
  return file_original != null && file_original.trim().length > 0 ? file_original.trim() : null;
}

/**
 * Returns the message of a post as quote lines ('>' + line), null if the post has no message.
 * @param {*} post_el 
 * @returns 
 */
function get_post_quote_text(post_el) {
  const message = post_el.querySelector('.post-message');
  if (message == null) {
    return null;
  }

  // NOTE: the rendered message keeps its line breaks next to the <br> tags, the text content has them
  const clone = message.cloneNode(true);
  clone.querySelectorAll('.truncated').forEach((element) => element.parentNode.removeChild(element));
  const lines = clone.textContent
    .replace(/\r/g, '')
    .replace(/^\s+|\s+$/g, '')
    .split('\n')
    .filter((line) => line.trim().length > 0);

  if (lines.length === 0) {
    return null;
  }

  return lines.map((line) => '>' + line).join('\n') + '\n';
}

/**
 * Inserts a quote of a post to the message: its text, its post number or its file name.
 * @param {string} cmd quote_text, quote_id or quote_file
 * @param {string} board_id 
 * @param {string} id 
 * @returns 
 */
function insert_quote_to_message(cmd, board_id, id) {
  const post_el = document.getElementById(board_id + '-' + id);
  if (post_el == null) {
    return;
  }

  let text = null;
  switch (cmd) {
    case 'quote_text':
      text = get_post_quote_text(post_el);
      break;
    case 'quote_id':
      text = '>>' + id + '\n';
      break;
    case 'quote_file':
      const file_original = get_file_original(post_el);
      if (file_original != null) {
        text = '>' + file_original + '\n';
      }
      break;
  }

  if (text == null) {
    return;
  }

  // if enabled: create quickreply window
  if (state.thread_quickreply) {
    open_quickreply_on_post(id);
  }

  insert_text_to_message(text);
}

/**
 * Initializes all post file thumbnail hrefs under target element.
 * @param {*} target 
 */
function init_post_thumb_links(target) {
  if (target == null) {
    target = document;
  }

  let post_thumb_links = target.getElementsByClassName('file-thumb-href');
  Array.from(post_thumb_links).forEach(element => {
    element.addEventListener('click', listener_post_thumb_link_click);
  });
}

/**
 * Initializes all dropdown menu buttons under target element.
 * @param {*} target 
 */
function init_dropdown_menu_buttons(target) {
  if (target == null) {
    target = document;
  }

  let dd_menu_btns = target.getElementsByClassName('dd-menu-btn');
  Array.from(dd_menu_btns).forEach(element => {
    element.addEventListener('click', listener_dropdown_menu_button_click);
    element.addEventListener('blur', listener_dropdown_menu_button_blur);
  });
}

/**
 * Initializes all post reference links under target element.
 * @param {*} target 
 */
function init_post_reference_links(target) {
  if (target == null) {
    target = document;
  }

  const post_ref_links = target.getElementsByClassName('reference');
  Array.from(post_ref_links).forEach(element => {
    element.addEventListener('mouseenter', listener_post_reference_link_mouseenter);
    element.addEventListener('mouseleave', listener_post_reference_link_mouseleave);
    element.addEventListener('click', listener_post_reference_link_click);

    // add mobile "#" hash link postfix for scrolling to post
    if (element.dataset.board_id != null && element.dataset.id != null) {
      create_mobile_ref_hash_link(element);
    }
  });
}

/**
 * Initializes all post backreference links, cleans up existing first.
 * @param {*} target 
 */
function init_post_backreference_links(newPosts) {
  console.time("** find post ids whose backreferences to modify");
  // find post ids with new links to them
  let target_to_sources = {}; // "int-12345" -> {id, ref}[]
  for (let np of newPosts || [document]) {
    for (let ql of np.querySelectorAll('.post:not(.preview) a.reference')) {
      // .board_id is board being linked to
      // .parent_id is the target thread id (if not OP)
      // .id is the postnum being linked to
      let sourceId = ql.closest('.post').id;
      let targetId = ql.dataset.board_id + "-" + ql.dataset.id;
      let sources = (target_to_sources[targetId] = (target_to_sources[targetId] || []));
      if (!sources.find((s) => s.id === sourceId))
        sources.push({
          id: sourceId,
          ref: ql,
        });
    }
  }
  console.timeEnd("** find post ids whose backreferences to modify");

  let num_notfound = 0;
  let num_added = 0;
  console.time("** add backreferences");
  for (let targetId in target_to_sources) {
    let target = document.getElementById(targetId);
    if (!target) {
      num_notfound++;
      continue;
    }

    // append to post-info section
    let target_post_info = target.querySelector('.post-info');

    for (let source of target_to_sources[targetId]) {
      // work out some variables
      let board_id = source.ref.dataset.board_id;
      let parent_id = source.ref.dataset.parent_id;
      let post_id = source.id.split('-')[1];

      // construct the backreference element
      let backreference = document.createElement('a');
      backreference.classList.add('backreference');
      if (parent_id == null) {
        backreference.href = '/' + board_id + '/' + post_id + '/';
        backreference.dataset.board_id = board_id;
        backreference.dataset.parent_id = post_id;
        backreference.dataset.id = post_id;
      } else {
        backreference.href = '/' + board_id + '/' + parent_id + '/#' + board_id + '-' + post_id;
        backreference.dataset.board_id = board_id;
        backreference.dataset.parent_id = parent_id;
        backreference.dataset.id = post_id;
      }
      backreference.textContent = '>>' + post_id;
      backreference.addEventListener('mouseenter', listener_post_reference_link_mouseenter);
      backreference.addEventListener('mouseleave', listener_post_reference_link_mouseleave);
      backreference.addEventListener('click', listener_post_reference_link_click);

      target_post_info.appendChild(document.createTextNode(' '));
      target_post_info.appendChild(backreference);
      create_mobile_ref_hash_link(backreference);
      num_added++;
    }
  }
  console.timeEnd("** add backreferences");
  console.log("num_added", num_added);
  console.log("num_notfound", num_notfound);
}

/**
 * Event listener: click on post hashid element.
 * Highlights posts with the same hashid.
 * @param {*} event 
 */
function listener_post_hashid_click(event) {
  const element = event.target.closest('.post-hashid-hash');
  if (element == null)
    return;
  event.preventDefault();

  // clear old highlights and highlight by current hashid
  const hashid = element.textContent;
  Array.from(document.getElementsByClassName('highlight'))
    .forEach(x => x.classList.remove('highlight'));
  Array.from(document.getElementsByClassName('post-hashid-hash'))
    .filter(x => x.textContent === hashid && !x.closest('.post-preview'))
    .forEach(x => x.closest('.reply')?.classList.add('highlight'));

  utils.locationHashClear();
}

/**
 * Initializes all post hashid fields with unique RGB color hash under target element.
 * @param {*} target 
 */
function init_post_hashid_features(target) {
  if (target == null) {
    target = document;
  }

  const hashid_table = {};
  const hashids = Array.from(target.getElementsByClassName('post-hashid-hash'));

  hashids.forEach(x => {
    const hashid = x.textContent;

    if (hashid_table[hashid] == null) {
      hashid_table[hashid] = 1;
    } else {
      hashid_table[hashid]++;
    }
  });

  hashids.forEach(x => {
    const hashid = x.textContent;

    // calculate hashid bg color by simple hash to rgb
    const hid_bg = utils.toHex(hashid);

    // calculate hashid bg color luminance
    const hid_bg_rgb = parseInt(hid_bg.substring(1), 16);
    const hid_bg_r = (hid_bg_rgb >> 16) & 0xff;
    const hid_bg_g = (hid_bg_rgb >> 8) & 0xff;
    const hid_bg_b = hid_bg_rgb & 0xff;
    const hid_bg_l = 0.2126 * hid_bg_r + 0.7152 * hid_bg_g + 0.0722 * hid_bg_b;

    // set the hashid bgcolor and also set font color based on luminance
    x.style.backgroundColor = hid_bg;
    x.style.color = hid_bg_l < 100 ? '#ffffff' : '#000000';

    // set hashid tooltip
    const count = hashid_table[hashid];
    x.title = count > 1 ? t('post.hashid.n', { count }) : t('post.hashid.1');
  });

  document.removeEventListener('click', listener_post_hashid_click);
  document.addEventListener('click', listener_post_hashid_click);
}

/**
 * Initializes features related to interpreting location.hash value.
 * - Post highlights (#ID)
 * - Insert post ref link to postform message (#qID)
 */
function init_location_hash_features() {
  function highlight_or_ref(hash) {
    if (hash.startsWith('#q')) {
      const post_id = hash.substring(2);

      // if enabled: create quickreply window
      if (state.thread_quickreply) {
        open_quickreply_on_post(post_id);
      }

      insert_ref_to_message(post_id);
      
      // reset hash to allow ref again
      utils.locationHashClear();
    } else if (hash.length > 1 && hash !== '#_') { // NOTE: '#_' is an empty hash, see polyfill.js
      create_post_highlight(hash.substring(1));
    }
  }

  if (location.hash.length > 1) {
    highlight_or_ref(location.hash);
  }
  
  window.addEventListener('hashchange', function(event) {
    highlight_or_ref(location.hash);
  });
}

function create_error_window(content) {
  const div_content = document.createElement('div');
  div_content.innerHTML = content;
  const fixed_window = ui_window.open(
    'errorwindow',
    t('window.error'),
    0,
    0,
    null,
    null,
    true,
    div_content
  );
  document.body.appendChild(fixed_window.element);
  const client_rect = fixed_window.element.getBoundingClientRect();
  fixed_window.setXY(
    window.innerWidth * 0.5 - client_rect.width * 0.5,
    window.innerHeight * 0.5 - client_rect.height * 0.5
  );
}

/**
 * Initializes features related to postform fields.
 * - Remember password (local cookie)
 */
function init_postform_features(target_id_prefix) {
  const post_form = document.querySelector(`#${target_id_prefix}form-post`);
  if (post_form == null) {
    return;
  }

  // update password fields appropriately
  let cookie_pass = storage.get_cookie('password');
  let postform_pass = post_form.querySelector(`#${target_id_prefix}form-post-password`);
  let deleteform_pass = document.getElementById('deleteform-password');

  let cookie_pass_expires = new Date();
  cookie_pass_expires.setFullYear(cookie_pass_expires.getFullYear() + 10);
  const save_password = (password) => {
    storage.set_cookie('password', password, 'Strict', cookie_pass_expires);

    if (deleteform_pass != null) {
      deleteform_pass.value = password;
    }
  };

  if (postform_pass != null) {
    if (cookie_pass != null) {
      postform_pass.value = cookie_pass;
      if (deleteform_pass != null) {
        deleteform_pass.value = cookie_pass;
      }
    }

    // NOTE: IE 9 has no input event for deleted text
    ['input', 'change'].forEach((type) => postform_pass.addEventListener(type, function(event) {
      save_password(event.target.value);
    }));
  }

  // remember the name of the poster (with the tripcode password)
  let postform_name = post_form.querySelector('input[name="name"]');
  if (postform_name != null) {
    postform_name.value = storage.get_lsvar('form_name', postform_name.value);

    ['input', 'change'].forEach((type) => postform_name.addEventListener(type, function(event) {
      storage.set_lsvar('form_name', event.target.value);
    }));
  }

  // setup submit handler
  if (post_form != null) {
    let submit_btn = post_form.querySelector('input[type=submit]');
    
    post_form.addEventListener('submit', (event) => {
      event.preventDefault();

      const file_input = post_form.querySelector('input[type=file]');
      if (file_input != null && file_input.files == null && file_input.value.length > 0) {
        create_error_window(t('window.error_upload'));
        return;
      }

      if (postform_pass != null && postform_pass.value.length === 0) {
        let password = storage.get_cookie('password');
        if (password == null || password.length === 0) {
          try {
            password = utils.randomPassword();
          } catch (error) {
            console.error('failed to generate a random password, posting without a password:', error);
            password = null;
          }
        }

        if (password != null) {
          postform_pass.value = password;
          save_password(password);
        }
      }
      
      submit_btn.disabled = true;
      fetch(post_form.action, {
        method: 'POST',
        credentials: 'same-origin', // NOTE: the default was 'omit' in FF < 61
        body: utils.encodeBinaryForm(utils.getFormData(post_form))
      }).then((data) => {
        data.text().then((response) => {
          try {
            const data_json = JSON.parse(response);

            // 200 OK, follow redirect
            if (data.status === 200 && data_json['redirect_url'] != null) {
              window.location.href = data_json['redirect_url'];
              setTimeout(() => {
                window.location.reload(true);
              }, 250);
            // xxx ERROR, show error window
            } else {
              create_error_window(data_json['error_message']);
              submit_btn.disabled = false;
            }
          } catch (error) {
            create_error_window(response);
            submit_btn.disabled = false;
          }
        });
      }).catch((error) => {
        create_error_window(error);
        submit_btn.disabled = false;
      });
    });
  }

  // init post formatting buttons
  if (post_form != null) {
    let formatting_btns = post_form.getElementsByClassName('format-btn');
    Array.from(formatting_btns).forEach(element => {
      element.addEventListener('click', (event) => {
        insert_format_to_message(event.currentTarget.dataset.format);
      });
    });
  }

  // init kaomoji insert buttons
  if (post_form != null) {
    const kaomoji_toggle = post_form.querySelector(`#${target_id_prefix}form-post-kaomoji-toggle`);
    const kaomoji_arrow = post_form.querySelector(`#${target_id_prefix}form-post-kaomoji-toggle-arrow`);
    const kaomoji_div = post_form.querySelector(`#${target_id_prefix}form-post-kaomoji-container`);
    if (kaomoji_toggle != null && kaomoji_arrow != null && kaomoji_div != null) {
      kaomoji_toggle.addEventListener('click', (event) => {
        event.preventDefault();

        kaomoji_div.style.display = kaomoji_div.style.display === 'none' ? '' : 'none';
        if (!kaomoji_arrow.classList.contains('dropdown-toggle-open')) {
          kaomoji_arrow.classList.add('dropdown-toggle-open');
        } else {
          kaomoji_arrow.classList.remove('dropdown-toggle-open');
        }
      });

      const kaomoji_btns = post_form.getElementsByClassName('kaomoji-btn');
      Array.from(kaomoji_btns).forEach(element => {
        element.addEventListener('click', (event) => {
          insert_text_to_message('[kao]' + event.currentTarget.dataset.kaomoji + '[/kao]');
        });
      });
    }
  }

  // init file pasting
  if (post_form != null) {
    let postform_message = post_form.querySelector(`#${target_id_prefix}form-post-message`);
    postform_message.addEventListener('paste', (event) => {
      if (event.clipboardData?.files?.length > 0) {
        event.preventDefault();
        let fileInput = post_form.querySelector(`#${target_id_prefix}form-file`);
        if (fileInput !== null) {
          utils.setInputFiles(fileInput, Array.from(event.clipboardData.files));
        }
      }
    });
  }

  // init board info fetching (main boards only)
  const board_select = post_form.querySelector(`#${target_id_prefix}board`);
  const board_info_container = document.getElementById('board-info-container');
  if (board_select != null && board_info_container != null) {
    board_select.addEventListener('change', (event) => {
      const board_id = event.target.value;
      if (board_id === '') {
        board_info_container.innerHTML = '';
        return;
      }
      fetch(`/${board_id}/info`, { credentials: 'same-origin' })
        .then((response) => response.text())
        .then((html) => {
          board_info_container.innerHTML = html;
        });
    });
  }

  // init file drawing (Tegaki)
  if (post_form != null) {
    const postform_draw = post_form.querySelector(`#${target_id_prefix}form-draw`);
    if (postform_draw != null && !is_tegaki_supported()) {
      postform_draw.style.display = 'none';
    } else if (postform_draw != null) {
      postform_draw.addEventListener('click', (event) => {
        console.log('tegaki: created');
  
        window.Tegaki.open({
          onDone: tegaki_on_done,
          onCancel: tegaki_on_cancel,
          width: 512,
          height: 512,
          saveReplay: true,
          replayMode: false,
        });
      });
    }
  }
}

/**
 * Initializes features related to deleteform fields.
 */
function init_deleteform_features() {
  const delete_form = document.getElementById('deleteform');

  // setup submit handler
  if (delete_form != null) {
    let submit_btn = delete_form.querySelector('input[type=submit]');

    delete_form.addEventListener('submit', (event) => {
      event.preventDefault();
      
      submit_btn.disabled = true;
      fetch(delete_form.action, {
        method: 'POST',
        credentials: 'same-origin',
        body: new URLSearchParams(new FormData(delete_form))
      }).then((data) => {
        data.text().then((response) => {
          try {
            const data_json = JSON.parse(response);

            // 200 OK, follow redirect
            if (data.status === 200 && data_json['redirect_url'] != null) {
              window.location.href = data_json['redirect_url'];
              setTimeout(() => {
                window.location.reload(true);
              }, 250);
            // xxx ERROR, show error window
            } else {
              create_error_window(data_json['error_message']);
              submit_btn.disabled = false;
            }
          } catch (error) {
            create_error_window(response);
            submit_btn.disabled = false;
          }
        });
      }).catch((error) => {
        create_error_window(error);
        submit_btn.disabled = false;
      });
    });
  }
}

/**
 * Initializes features related to thread view.
 * @returns 
 */
function init_thread_features() {
  const mode = document.getElementById('mode');
  if (mode == null || mode.dataset.mode !== 'reply') {
    return;
  }

  const get_last_post_id = (target) => {
    if (target == null) {
      target = document;
    }
    
    const thread_div = target.querySelector('.thread');
    let last_post_div = null;
    if (thread_div != null) {
      last_post_div = thread_div.lastElementChild.querySelector('.post:not(.preview)');
    } else {
      last_post_div = Array.from(target.querySelectorAll('.post:not(.preview)')).pop();
    }

    return last_post_div != null
      ? parseInt(last_post_div.id.split('-')[1], 10)
      : null;
  };

  if (state.thread_auto_update.enabled) {
    state.thread_auto_update.post_id_after = get_last_post_id();
    state.thread_auto_update.interval = setInterval(() => {
      fetch(utils.removeTrailingSlash(window.location.pathname) + '/replies/?post_id_after=' + state.thread_auto_update.post_id_after, {
        method: 'GET',
        credentials: 'same-origin'
      }).then((response) => response.text())
        .then((data) => {
          if (data == null || data.length === 0) {
            return;
          }

          // create temp div to hold the elements
          let tmp_div = document.createElement('div');
          tmp_div.innerHTML = data;

          // validate temp div contents (caching issues could cause same response as before)
          const tmp_div_last_post_id = get_last_post_id(tmp_div);
          if (!Number.isInteger(tmp_div_last_post_id) || tmp_div_last_post_id <= state.thread_auto_update.post_id_after) {
            return;
          }

          // init features for the new post elements
          console.time('init_post_thumb_links');
          init_post_thumb_links(tmp_div);
          console.timeEnd('init_post_thumb_links');

          console.time('init_dropdown_menu_buttons');
          init_dropdown_menu_buttons(tmp_div);
          console.timeEnd('init_dropdown_menu_buttons');

          console.time('init_post_reference_links');
          init_post_reference_links(tmp_div);
          console.timeEnd('init_post_reference_links');

          console.time('init_post_hashid_features');
          init_post_hashid_features(tmp_div);
          console.timeEnd('init_post_hashid_features');

          // move the new post elements from temp div to thread div
          const thread_div = document.querySelector('.thread');
          thread_div.appendChild(document.createElement('hr'));
          let new_posts = Array.from(tmp_div.children);
          new_posts.forEach((child) => {
            thread_div.appendChild(child);
          });

          console.time('init_post_backreference_links');
          init_post_backreference_links(new_posts);
          console.timeEnd('init_post_backreference_links');

          state.thread_auto_update.post_id_after = tmp_div_last_post_id;
        });
    }, 10000);
  }
}

function init_boardselect_mobile_features() {
  const select = document.getElementById('boardselect-mobile');
  if (select == null) {
    return;
  }

  select.addEventListener('change', (event) => {
    window.location.href = `/${event.target.value}/`;
  });
}

/**
 * Initializes features related to the settings menu button.
 */
function init_settings_features() {
  apply_settings();

  const anchors = document.querySelectorAll('#boardmenu-desktop-settings,#boardmenu-mobile-settings');
  if (anchors.length === 0) {
    return;
  }

  const settings_anchor_click_handler = (event) => {
    event.preventDefault();
    
    const existing_element = document.getElementById('settingswindow');
    if (existing_element) {
      existing_element.remove();
    } else {
      create_settings_window([
        { name: t('settings.ui_language'), type: 'select', options: available_languages, def: current_lang, callback: (target) => {
          let lang_expires = new Date();
          lang_expires.setFullYear(lang_expires.getFullYear() + 10);
          target.addEventListener('change', (event) => {
            storage.set_cookie('lang', event.target.value, 'Strict', lang_expires);
            location.reload();
          });
        } },
        { name: t('settings.ui_style'), id: 'stylepicker', type: 'element', callback: (target) => {
          let style_expires = new Date();
          style_expires.setFullYear(style_expires.getFullYear() + 10);
          target.addEventListener('change', (event) => {
            storage.set_cookie('style', event.target.value, 'Strict', style_expires);
            location.reload();
          });
        } },
        { name: t('settings.menubar_detach'), key: 'menubar_detach', type: 'bool', def: state.menubar_detach },
        { name: t('settings.thread_quickreply'), key: 'thread_quickreply', type: 'bool', def: state.thread_quickreply },
        { name: t('settings.thread_auto_update'), key: 'thread_auto_update', type: 'bool', def: state.thread_auto_update },
        { name: t('settings.audio_loop'), key: 'audio_loop', type: 'bool', def: state.audio_loop },
        { name: t('settings.video_loop'), key: 'video_loop', type: 'bool', def: state.video_loop },
        { name: t('settings.audio_autoclose'), key: 'audio_autoclose', type: 'bool', def: state.audio_autoclose },
        { name: t('settings.video_autoclose'), key: 'video_autoclose', type: 'bool', def: state.video_autoclose },
        { name: t('settings.audio_volume'), key: 'audio_volume', type: 'float_slider', min: 0, max: 1, step: 0.1, def: state.audio_volume },
        { name: t('settings.video_volume'), key: 'video_volume', type: 'float_slider', min: 0, max: 1, step: 0.1, def: state.video_volume },
        { name: t('settings.flash_volume'), key: 'swf_volume', type: 'float_slider', min: 0, max: 1, step: 0.1, def: state.swf_volume },
        { name: t('settings.mod_volume'), key: 'mod_volume', type: 'float_slider', min: 0, max: 1, step: 0.1, def: state.mod_volume },
        { name: t('settings.mod_stereo'), key: 'mod_stereo', type: 'float_slider', min: 0, max: 1, step: 0.1, def: state.mod_stereo },
        { name: t('settings.css_override'), key: 'css_override', type: 'string_multiline', def: '' },
        { name: t('settings.js_override'), key: 'js_override', type: 'string_multiline', def: '' },
      ]);
    }
  };

  anchors.forEach((x) => x.addEventListener('click', settings_anchor_click_handler));
}

/**
 * Initializes features related to the board filter on main-type boards.
 */
function init_board_filter_features() {
  const toggle = document.getElementById('board-filter-toggle');
  const arrow = document.getElementById('board-filter-toggle-arrow');
  const form = document.getElementById('board-filter-form');
  if (toggle == null || arrow == null || form == null) {
    return;
  }

  toggle.addEventListener('click', (event) => {
    event.preventDefault();
    
    form.style.display = form.style.display === 'none' ? '' : 'none';
    if (!arrow.classList.contains('dropdown-toggle-open')) {
      arrow.classList.add('dropdown-toggle-open');
    } else {
      arrow.classList.remove('dropdown-toggle-open');
    }
  });

  const reset_btn = document.getElementById('board-filter-reset');
  if (reset_btn != null) {
    reset_btn.addEventListener('click', (event) => {
      form.querySelectorAll('input[type=checkbox]').forEach((cb) => { cb.checked = false; });
      form.requestSubmit();
    });
  }

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    const submit_btn = form.querySelector('button[type=submit]');
    submit_btn.disabled = true;

    fetch(form.action, {
      method: 'POST',
      credentials: 'same-origin',
      body: new URLSearchParams(new FormData(form))
    }).then((data) => {
      if (data.status === 200) {
        window.location.reload();
      } else {
        submit_btn.disabled = false;
      }
    }).catch(() => {
      submit_btn.disabled = false;
    });
  });
}

function init_gallery_features() {
  const anchors = document.querySelectorAll('#boardmenu-desktop-gallery,#boardmenu-mobile-gallery');
  if (anchors.length === 0) {
    return;
  }

  const gallery_anchor_click_handler = (event) => {
    event.preventDefault();

    const div_gallery_container = gallery.create();
    const div_fixed_window = ui_window.open(
      'gallerywindow',
      t('window.gallery'),
      0,
      0,
      null,
      null,
      false,
      div_gallery_container
    );
    document.body.appendChild(div_fixed_window.element);
  };

  anchors.forEach((x) => x.addEventListener('click', gallery_anchor_click_handler));
}

function search_catalog(threads, search_str) {
  search_str = search_str.trim()

  if (search_str.length === 0) {
    threads.forEach((x) => x.element.style.display = '');
    return;
  }

  threads.forEach((x) => {
    if (x.subject.includes(search_str) || x.message.includes(search_str)) {
      x.element.style.display = '';
    } else {
      x.element.style.display = 'none';
    }
  });
}

function init_search_catalog_features() {
  const search_element = document.getElementById('search-catalog');
  if (!search_element) {
    return;
  }

  const threads = Array.from(document.querySelectorAll('.thread'))
    .map((x) => ({
      element: x,
      subject: x?.querySelector('.post-catalog-subject')?.textContent.toLowerCase() || '',
      message: x?.querySelector('.post-catalog-message')?.textContent.toLowerCase() || '',
    }));

  search_element.addEventListener('input', function(event) {
    search_catalog(threads, event.target.value);
    history.replaceState(null, '', document.location.pathname + `#s=${event.target.value}`);
  });

  function search_via_location_hash(hash) {
    if (hash.startsWith('#s=')) {
      const hash_parsed = hash.substring(3);
      search_element.value = hash_parsed;
      search_catalog(threads, hash_parsed);
    }
  }

  if (location.hash.length > 1) {
    search_via_location_hash(location.hash);
  }

  window.addEventListener('hashchange', function(event) {
    search_via_location_hash(location.hash);
  });
}

document.addEventListener('DOMContentLoaded', function(event) {
  console.time('init_settings_features');
  init_settings_features();
  console.timeEnd('init_settings_features');

  if (!location.pathname.includes('/catalog/') && !location.pathname.includes('/manage/')) {
    console.time('init_post_thumb_links');
    init_post_thumb_links();
    console.timeEnd('init_post_thumb_links');

    console.time('init_post_reference_links');
    init_post_reference_links();
    console.timeEnd('init_post_reference_links');

    console.time('init_post_backreference_links');
    init_post_backreference_links(null);
    console.timeEnd('init_post_backreference_links');

    console.time('init_location_hash_features');
    init_location_hash_features();
    console.timeEnd('init_location_hash_features');
  }

  console.time('init_dropdown_menu_buttons');
  init_dropdown_menu_buttons();
  console.timeEnd('init_dropdown_menu_buttons');

  console.time('init_post_hashid_features');
  init_post_hashid_features();
  console.timeEnd('init_post_hashid_features');
  
  console.time('init_postform_features');
  init_postform_features('');
  console.timeEnd('init_postform_features');
  
  console.time('init_deleteform_features');
  init_deleteform_features();
  console.timeEnd('init_deleteform_features');

  console.time('init_thread_features');
  init_thread_features();
  console.timeEnd('init_thread_features');

  console.time('init_boardselect_mobile_features');
  init_boardselect_mobile_features();
  console.timeEnd('init_boardselect_mobile_features');

  console.time('init_board_filter_features');
  init_board_filter_features();
  console.timeEnd('init_board_filter_features');

  console.time('init_gallery_features');
  init_gallery_features();
  console.timeEnd('init_gallery_features');

  if (location.pathname.includes('/catalog/')) {
    console.time('init_search_catalog_features');
    init_search_catalog_features();
    console.timeEnd('init_search_catalog_features');
  }
});

// Public API for js_override user scripts
window.miniboard = {
  state,
  storage,
  ui_window,
  gallery,
  utils,
  t,
  available_languages,
  current_lang,
  FILE_EXTS_IMAGE,
  FILE_EXTS_VIDEO,
  FILE_EXTS_AUDIO,
  FILE_EXTS_MOD,
  init: {
    settings_features: init_settings_features,
    post_thumb_links: init_post_thumb_links,
    post_reference_links: init_post_reference_links,
    post_backreference_links: init_post_backreference_links,
    location_hash_features: init_location_hash_features,
    dropdown_menu_buttons: init_dropdown_menu_buttons,
    post_hashid_features: init_post_hashid_features,
    postform_features: init_postform_features,
    deleteform_features: init_deleteform_features,
    thread_features: init_thread_features,
    boardselect_mobile_features: init_boardselect_mobile_features,
    board_filter_features: init_board_filter_features,
    gallery_features: init_gallery_features,
  },
  apply_settings,
  insert_ref_to_message,
  insert_format_to_message,
  create_quickreply_window,
  open_quickreply_on_post,
  create_settings_window,
  create_error_window,
  create_post_highlight,
  get_finfo,
};
