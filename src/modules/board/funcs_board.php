<?php

use Psr\Http\Message\UploadedFileInterface;
use minichan\core\SwfParser;
use minichan\core\SwfParserException;
use minichan\models\PostEvent;

require_once __ROOT__ . '/common/config.php';
require_once __ROOT__ . '/common/constants.php';
require_once __ROOT__ . '/core/config_store.php';
require_once __ROOT__ . '/core/swf_parser.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/models/post_history.php';

/**
 * Validate user access to target board.
 */
function funcs_board_check_access(array $board_cfg, ?int $user_role): bool {
  // board does not require role -> allow access
  $req_role = $board_cfg['req_role'];
  if ($req_role == null) {
    return true;
  }

  // board requires role but user has no role -> block access
  if ($user_role == null) {
    return false;
  }

  // board requires role but user role is insufficient -> block access
  if ($user_role > $req_role) {
    return false;
  }

  // board requires role and user role is sufficient -> allow access
  return true;
}

/**
 * Returns the captcha config key of a form context: 'board' (new thread), 'thread' (reply) or 'report'.
 */
function funcs_board_captcha_key(string $context): string {
  return match ($context) {
    'board' => 'captcha_thread',
    'thread' => 'captcha_reply',
    'report' => 'captcha_report',
  };
}

/**
 * Returns true if the board requires a captcha in the form context, see funcs_board_captcha_key().
 */
function funcs_board_captcha_required(array $board_cfg, string $context): bool {
  return $board_cfg[funcs_board_captcha_key($context)] === true;
}

/**
 * Returns true if the post form of the board shows a captcha in the form context.
 *
 * The post form of a main-type board posts to a board selected in the form, it shows a captcha if the main-type board
 * or any of the selectable boards requires one. Otherwise a captcha required by the selected board could not be solved.
 */
function funcs_board_form_captcha_required(array $board_cfg, string $context): bool {
  if (funcs_board_captcha_required($board_cfg, $context)) {
    return true;
  }

  if ($board_cfg['type'] !== 'main') {
    return false;
  }

  foreach (funcs_common_get_boards() as $target_cfg) {
    if ($target_cfg['type'] !== 'main' && funcs_board_captcha_required($target_cfg, $context)) {
      return true;
    }
  }

  return false;
}

function funcs_board_is_capcode_post(array $board_cfg, array $input): bool {
  if (!funcs_common_is_logged_in()) {
    return false;
  }

  return (isset($input['capcode']) && $input['capcode'] == true) || $board_cfg['req_role'] != null;
}

/**
 * Returns the name of a post, or the default name of the board (anonymous) if the post has no name and no tripcode.
 */
function funcs_board_default_name(array $board_cfg, ?string $name, ?string $tripcode = null): string {
  $name = (string) $name;
  $default = (string) ($board_cfg['anonymous'] ?? '');

  return trim($name) === '' && ($tripcode ?? '') === '' && $default !== '' ? $default : $name;
}

/**
 * Returns the subject of a post, or the default subject of the board (default_subject) if the subject is empty.
 */
function funcs_board_default_subject(array $board_cfg, ?string $subject): string {
  $subject = (string) $subject;
  $default = (string) ($board_cfg['default_subject'] ?? '');

  return trim($subject) === '' && $default !== '' ? $default : $subject;
}

/**
 * Returns the message of a post, or the default message of the board (default_message) if the message is empty.
 */
function funcs_board_default_message(array $board_cfg, ?string $message): string {
  $message = (string) $message;
  $default = (string) ($board_cfg['default_message'] ?? '');

  return trim($message) === '' && $default !== '' ? $default : $message;
}

/**
 * Resets the age of the current session, it has to wait 'session_age_min' seconds again before it can post.
 */
function funcs_board_reset_session_age(): void {
  $_SESSION['created'] = time();
}

/**
 * Returns the country code to store in a post: any country if the board has flags enabled, otherwise only T1/VPN.
 */
function funcs_board_post_country(array $board_cfg, ?string $country): ?string {
  return $board_cfg['flags'] == true || $country === 't1' || $country === 'vpn' ? $country : null;
}

/**
 * Creates a new post object.
 */
function funcs_board_create_post(string $ip, ?string $country, array $board_cfg, ?int $parent_id, ?string $salt, ?array $file_info, array $file, array $input): array {
  // handle anonfile flag
  if ($file_info != null && isset($input['anonfile']) && $input['anonfile'] == true) {
    $file['file_original'] = substr(str_shuffle('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'), 1, 8) . '.' . $file_info['ext'];
  }

  // use the default subject and message of the board if empty
  $input['subject'] = funcs_board_default_subject($board_cfg, $input['subject']);
  $input['message'] = funcs_board_default_message($board_cfg, $input['message']);

  // render message
  $message = funcs_board_render_message($board_cfg['id'], $parent_id, $input['message'], $board_cfg['truncate']);

  // parse name, additionally handle trip and secure trip
  $name_trip = funcs_common_generate_tripcode($input['name'], $board_cfg['tripcode_salt']);
  $name_trip[0] = funcs_common_clean_field($name_trip[0]);
  if ($name_trip[1] != null) {
    $name_trip[1] = funcs_common_clean_field($name_trip[1]);
  }

  // use the default name of the board if the post has no name and no tripcode
  $name_trip[0] = funcs_board_default_name($board_cfg, $name_trip[0], $name_trip[1]);

  $email = funcs_common_clean_field($input['email']);
  $timestamp = time();

  // handle capcode flag
  $role = null;
  if (funcs_board_is_capcode_post($board_cfg, $input)) {
    $role = funcs_common_get_role();
  }
  
  // generate new thread salt for OPs, inherit parent salt for replies
  $salt = $salt ?? md5(random_bytes(32));

  // generate hashed ID
  $hashid = null;
  if (isset($board_cfg['hashid_salt']) && strlen($board_cfg['hashid_salt']) >= 2) {
    $hashid = funcs_common_generate_hashid($salt, $ip, $board_cfg['hashid_salt']);
  }

  // set nameblock country code if flags enabled OR country code is T1/VPN
  $country_nb = null;
  if ($board_cfg['flags'] == true || $country === 't1' || $country === 'vpn') {
    $country_nb = $country;
  }

  // render nameblock
  $nameblock = funcs_board_render_nameblock($name_trip[0], $name_trip[1], $email, $hashid, $country_nb, $role, $timestamp);

  return [
    'board_id'            => $board_cfg['id'],
    'parent_id'           => $parent_id,
    'salt'                => $salt,
    'req_role'            => $board_cfg['req_role'],
    'role'                => $role,
    'name'                => $name_trip[0],
    'tripcode'            => $name_trip[1],
    'nameblock'           => $nameblock,
    'email'               => funcs_common_clean_field($input['email']),
    'subject'             => funcs_common_clean_field($input['subject']),
    'message'             => $input['message'],
    'message_rendered'    => $message['rendered'],
    'message_truncated'   => $message['truncated'],
    'password'            => (isset($input['password']) && strlen($input['password']) > 0) ? funcs_common_hash_password($input['password']) : null,
    'file'                => $file['file'],
    'file_rendered'       => $file['file_rendered'],
    'file_hex'            => $file['file_hex'],
    'file_original'       => funcs_common_clean_field($file['file_original']),
    'file_size'           => $file['file_size'],
    'file_size_formatted' => $file['file_size_formatted'],
    'file_mime'           => $file['file_mime'],
    'file_meta'           => $file['file_meta'],
    'image_width'         => $file['image_width'],
    'image_height'        => $file['image_height'],
    'thumb'               => $file['thumb'],
    'thumb_width'         => $file['thumb_width'],
    'thumb_height'        => $file['thumb_height'],
    'audio_album'         => $file['audio_album'],
    'embed'               => $file['embed'],
    'timestamp'           => $timestamp,
    'bumped'              => $timestamp,
    'ip'                  => $ip,
    'country'             => $country,
  ];
}

/**
 * Renders the nameblock-prop of a post object.
 */
function funcs_board_render_nameblock(string $name, ?string $tripcode, ?string $email, ?string $hashid, ?string $country, ?int $role, int $timestamp): string {
  $nameblock = '';

  if (isset($email) && strlen($email) > 0) {
    $nameblock .= "<a href='mailto:{$email}'><span class='post-name'>{$name}</span></a>";
  } else {
    $nameblock .= "<span class='post-name'>{$name}</span>";
  }

  if (isset($tripcode) && strlen($tripcode) > 0) {
    $nameblock .= "<span class='post-trip'>!{$tripcode}</span>";
  }

  $nameblock .= "\n";

  if (isset($hashid) && strlen($hashid) > 0 && $role == null) {
    $nameblock .= "<span class='post-hashid'>(ID: <span class='post-hashid-hash'>{$hashid}</span>)</span>";
    $nameblock .= "\n";
  }

  if (isset($country) && strlen($country) > 0) {
    $nameblock .= "<span class='flag flag-{$country}' title='{$country}'></span>";
    $nameblock .= "\n";
  }

  switch ($role) {
    case MB_ROLE_SUPERADMIN:
    case MB_ROLE_ADMIN:
      $nameblock .= '<span class="post-cap cap-admin">## Admin</span>';
      break;
    case MB_ROLE_MODERATOR:
      $nameblock .= '<span class="post-cap cap-mod">## Mod</span>';
      break;
    case MB_ROLE_SYSTEM:
      $nameblock .= '<span class="post-cap cap-system">## System</span>';
      break;
    default:
      break;
  }

  $nameblock .= "\n<span class='post-datetime'>" . date(cfg('dateformat'), $timestamp) . "</span>\n";

  return $nameblock;
}

/**
 * Renders a Shift_JIS art block ([aa]...[/aa]) of an escaped message, its text is shown as typed.
 */
function funcs_board_render_aa(string $block): string {
  // strip the tags, and the line breaks right after [aa] and right before [/aa]
  $text = str_replace(["\r\n", "\r"], "\n", substr($block, strlen('[aa]'), -strlen('[/aa]')));
  $text = preg_replace('/\A\n|\n\z/', '', $text);

  return '<pre class="aa" lang="ja">' . $text . '</pre>';
}

/**
 * Renders the message_rendered and message_truncated -props of a post object.
 */
function funcs_board_render_message(string $board_id, ?int $parent_id, string $input, int $truncate): array {
  // escape message HTML entities
  $message = funcs_common_clean_field($input);

  // set aside Shift_JIS art blocks to be inserted as typed, and break long words of the rest
  // NOTE: a placeholder starts with '<', which is escaped in the message, so it cannot be typed in a message
  $aa_blocks = [];
  $parts = preg_split('/(\[aa\].*?\[\/aa\])/is', $message, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$message];
  $message = '';
  foreach ($parts as $i => $part) {
    if ($i % 2 === 0) {
      $message .= funcs_common_break_long_words($part, max_len: 256);
    } else {
      $placeholder = '<aa:' . count($aa_blocks) . '>';
      $aa_blocks[$placeholder] = $part;
      $message .= $placeholder;
    }
  }

  // preprocess message reference links (same board)
  $message = preg_replace_callback('/(&gt;&gt;)([0-9]{1,16})/m', function ($matches) use ($board_id, $parent_id) {
    $post = select_post($board_id, intval($matches[2]));

    if ($post) {
      $post_parent_id = ($post['parent_id'] == null) ? $post['post_id'] : $post['parent_id'];
      $post_text_suffix = ($post_parent_id !== $parent_id) ? ' (Cross-thread)' : '';
      
      $data_fields = "data-board_id='{$post['board_id']}' data-parent_id='{$post_parent_id}' data-id='{$post['post_id']}'";
      return "<a class='reference' {$data_fields} href='/{$post['board_id']}/{$post_parent_id}/#{$post['board_id']}-{$post['post_id']}'>{$matches[0]}{$post_text_suffix}</a>";
    }

    return $matches[0];
  }, $message);

  // preprocess message reference links (any board)
  $message = preg_replace_callback('/(&gt;&gt;&gt;)\/([a-z]{1,10})\/([0-9]{1,16})/m', function ($matches) {
    $post = select_post($matches[2], intval($matches[3]));

    if ($post) {
      $post_parent_id = ($post['parent_id'] == null) ? $post['post_id'] : $post['parent_id'];

      $data_fields = "data-board_id='{$post['board_id']}' data-parent_id='{$post_parent_id}' data-id='{$post['post_id']}'";
      return "<a class='reference' {$data_fields} href='/{$post['board_id']}/{$post_parent_id}/#{$post['board_id']}-{$post['post_id']}'>{$matches[0]}</a>";
    }

    return $matches[0];
  }, $message);

  // preprocess message board links
  $message = preg_replace_callback('/(&gt;&gt;&gt;)\/([a-z]{1,10})\/(?![0-9])/m', function ($matches) {
    $board = funcs_common_get_boards()[$matches[2]] ?? null;

    if ($board) {
      return "<a class='reference' href='/{$board['id']}/'>{$matches[0]}</a>";
    }

    return $matches[0];
  }, $message);

  // preprocess message links
  $message = preg_replace(REGEX_MATCH_URL, '<a href="$0" target="_blank">$0</a>', $message);

  // preprocess message quotes
  $message = preg_replace('/(^&gt;)(?!&gt;)([^\r\n]+)/m', '<span class="quote">$0</span>', $message);

  // preprocess message bbcode
  $message = preg_replace('/\[b\](.*?)\[\/b\]/ims', '<b>$1</b>', $message);
  $message = preg_replace('/\[i\](.*?)\[\/i\]/ims', '<i>$1</i>', $message);
  $message = preg_replace('/\[u\](.*?)\[\/u\]/ims', '<u>$1</u>', $message);
  $message = preg_replace('/\[s\](.*?)\[\/s\]/ims', '<s>$1</s>', $message);
  $message = preg_replace('/\[sup\](.*?)\[\/sup\]/ims', '<sup>$1</sup>', $message);
  $message = preg_replace('/\[sub\](.*?)\[\/sub\]/ims', '<sub>$1</sub>', $message);
  $message = preg_replace('/\[code\](.*?)\[\/code\]/ims', '<pre>$1</pre>', $message);
  $message = preg_replace('/\[spoiler\](.*?)\[\/spoiler\]/ims', '<span class="spoiler">$1</span>', $message);
  $message = preg_replace('/\[kao\](.{1,100}?)\[\/kao\]/im', '<span class="kaomoji" lang="ja">$1</span>', $message);

  // convert message line endings
  $message = nl2br($message, false);

  // strip HTML tags inside <pre></pre>, a Shift_JIS art block inside a code block is shown as typed
  $message = preg_replace_callback('/\<pre\>(.*?)\<\/pre\>/ms', function ($matches) use ($aa_blocks) {
    return '<pre>' . strip_tags(strtr($matches[1], $aa_blocks)) . '</pre>';
  }, $message);

  // insert Shift_JIS art blocks
  $message = strtr($message, array_map('funcs_board_render_aa', $aa_blocks));

  // get truncated message
  $message_truncated = $message;
  $message_truncated_flag = funcs_common_truncate_string_linebreak($message_truncated, $truncate, true);

  return [
    'rendered'  => $message,
    'truncated' => $message_truncated_flag ? $message_truncated : null
  ];
}

/**
 * Validates an uploaded file for errors/abuse.
 */
function funcs_board_validate_upload(?array $input, bool $no_file_ok, bool $spoiler, array $mime_types, int $max_bytes): ?array {
  // check errors
  if (!isset($input)) {
    throw new AppException('funcs_board', 'validate_upload', "file upload error: input NULL", SC_BAD_REQUEST);
  }
  $error = $input['error'];
  if ($error === UPLOAD_ERR_NO_FILE && $no_file_ok) {
    return null;
  } else if ($error !== UPLOAD_ERR_OK) {
    throw new AppException('funcs_board', 'validate_upload', "file upload error: {$error}", SC_BAD_REQUEST);
  }

  // get temp file handle
  $tmp_file = $input['tmp_name'];
  $cli_file = $input['name'];

  // validate MIME type
  $finfo = finfo_open(FILEINFO_MIME);
  $file_mime = explode(';', finfo_file($finfo, $tmp_file))[0];
  finfo_close($finfo);

  // NOTE: mp3 files are tricky! check for id3v1 and id3v2 tags if finfo_file fails...
  $file_ext_pathinfo = pathinfo($cli_file, PATHINFO_EXTENSION);
  if ($file_mime === 'application/octet-stream' && $file_ext_pathinfo === 'mp3') {
    $get_id3 = new getID3;
    $id3_info = $get_id3->analyze($tmp_file);
    if (isset($id3_info['id3v1']) || isset($id3_info['id3v2'])) {
      $file_mime = 'audio/mpeg';
    }
  }
  // NOTE: med files do not contain mime-type in magic.mgc database
  else if ($file_mime === 'application/octet-stream' && $file_ext_pathinfo === 'med') {
    $file_handle = fopen($tmp_file, 'rb');
    $mmd_id = fread($file_handle, 4);
    fclose($file_handle);
    if ($mmd_id != false && in_array($mmd_id, ['MMD0', 'MMD1', 'MMD2', 'MMD3'])) {
      $file_mime = 'audio/x-mod';
    }
  }
  // NOTE: tegaki replays do not contain mime-type in magic.mgc database (obviously)
  else if ($file_mime === 'application/octet-stream' && $file_ext_pathinfo === 'tgkr') {
    $file_handle = fopen($tmp_file, 'rb');
    $tgk_id = fread($file_handle, 3);
    fclose($file_handle);
    if ($tgk_id != false && $tgk_id === (chr(0x54) . chr(0x47) . chr(0x4B))) {
      $file_mime = 'application/x-tegaki'; // made-up mime for .tgkr
    }
  }
  // NOTE: magic.mgc database does not detect lzma compressed (ZWS) swf files, only FWS and CWS
  else if ($file_mime === 'application/octet-stream' && strtolower($file_ext_pathinfo) === 'swf') {
    $file_handle = fopen($tmp_file, 'rb');
    $swf_head = fread($file_handle, 4);
    fclose($file_handle);
    if ($swf_head != false && SwfParser::has_signature($swf_head)) {
      $file_mime = 'application/x-shockwave-flash';
    }
  }

  if (!isset($mime_types[$file_mime])) {
    throw new AppException('funcs_board', 'validate_upload', "file mime type invalid: {$file_mime}", SC_BAD_REQUEST);
  }

  // calculate md5 hash
  $file_md5 = ($spoiler === true ? 'spoiler/' : '') . md5_file($tmp_file);

  // convert avif to png
  if ($file_mime === 'image/avif') {
    $tmp_image = new Imagick($tmp_file);
    $tmp_image->setImageFormat('png');
    $tmp_image->writeImage($tmp_file);
    $file_mime = 'image/png';
  // convert mkv to mp4 (copy data only)
  } else if ($file_mime === 'video/x-matroska') {
    $new_file_path = funcs_board_video_copy_codec($tmp_file, 'mp4');
    if ($new_file_path != null) {
      rename($new_file_path, $tmp_file);
      $file_mime = 'video/mp4';
    } else {
      throw new AppException('funcs_board', 'validate_upload', "unable to copy video/audio codec data from matroska container to mp4 container", SC_BAD_REQUEST);
    }
  }

  $file_exts = $mime_types[$file_mime];

  if (count($file_exts) > 1) {
    $file_ext_idx = array_search(strtolower($file_ext_pathinfo), $file_exts);

    if ($file_ext_idx === false) {
      throw new AppException('funcs_board', 'validate_upload', "file extension invalid: {$file_ext_pathinfo}", SC_BAD_REQUEST);
    }

    $file_ext = $file_exts[$file_ext_idx];
  } else {
    $file_ext = $file_exts[0];
  }

  // validate file size
  $file_size = filesize($tmp_file);
  if ($file_size > $max_bytes) {
    throw new AppException('funcs_board', 'validate_upload', "file size exceeds limit: {$file_size} bytes > {$max_bytes} bytes", SC_BAD_REQUEST);
  }

  // read swf metadata, rejects malformed files and decompression bombs before the file is stored
  $file_meta = null;
  if ($file_mime === 'application/x-shockwave-flash') {
    try {
      $file_meta = SwfParser::parse($tmp_file);
    } catch (SwfParserException $e) {
      throw new AppException('funcs_board', 'validate_upload', "invalid swf file: {$e->getMessage()}", SC_BAD_REQUEST, $e);
    } catch (\RuntimeException $e) {
      throw new AppException('funcs_board', 'validate_upload', "failed to read swf file: {$e->getMessage()}", SC_INTERNAL_ERROR, $e);
    }
  }

  return [
    'tmp'            => $tmp_file,
    'cli'            => $cli_file,
    'mime'           => $file_mime,
    'ext'            => $file_ext,
    'size'           => $file_size,
    'md5'            => $file_md5,
    'meta'           => $file_meta
  ];
}

/**
 * Moves an uploaded tmp file to a persistent path with the same permissions move_uploaded_file() would set.
 */
function funcs_board_move_upload(string $tmp_file, string $file_path): bool {
  return rename($tmp_file, $file_path) && chmod($file_path, 0666 & ~umask());
}

/**
 * Processes an uploaded file, stores the file in a persistent path and returns an array containing the results.
 */
function funcs_board_execute_upload(?array $file_info, array $file_collisions, bool $spoiler, int $max_w = 250, int $max_h = 250): array {
  // return if no file was uploaded
  if ($file_info == null) {
    return [
      'file'                => '',
      'file_rendered'       => '',
      'file_hex'            => '',
      'file_original'       => '',
      'file_size'           => 0,
      'file_size_formatted' => '',
      'file_mime'           => null,
      'file_meta'           => null,
      'image_width'         => 0,
      'image_height'        => 0,
      'thumb'               => '',
      'thumb_width'         => 0,
      'thumb_height'        => 0,
      'audio_album'         => null,
      'embed'               => 0
    ];
  }

  // either use the uploaded file or an already existing file
  if (empty($file_collisions)) {
    $file_name = time() . substr(microtime(), 2, 3) . '.' . $file_info['ext'];
    $file_dir = '/src/';
    $file_path = __PUBLIC__ . $file_dir . $file_name;
    if (!funcs_board_move_upload($file_info['tmp'], $file_path)) {
      throw new AppException('funcs_board', 'execute_upload', "failed to move the uploaded tmp file to a persistent location", SC_INTERNAL_ERROR);
    }
    $file_hex = $file_info['md5'];
    $file_size = $file_info['size'];
    $file_size_formatted = funcs_common_human_filesize($file_size);
    $file_mime = $file_info['mime'];
    $thumb_file_name = 'thumb_' . $file_name . '.png';
    $thumb_dir = '/src/';
    $thumb_file_path = __PUBLIC__ . $thumb_dir . $thumb_file_name;
    $album_file_name = null;
    $album_dir = '/src/';

    // run convert to auto-orient images based on EXIF-data
    switch ($file_info['mime']) {
      case 'image/jpeg':
      case 'image/pjpeg':
      case 'image/png':
      case 'image/webp':
        $convert_status = funcs_board_auto_orient($file_path);
        if ($convert_status !== 0) {
          unlink($file_path);
          throw new AppException('funcs_board', 'execute_upload', "failed to auto-orient image file, convert status: {$convert_status}", SC_INTERNAL_ERROR);
        }
        break;
    }

    // run exiftool on supported file extensions
    switch ($file_info['mime']) {
      case 'image/jpeg':
      case 'image/pjpeg':
      case 'image/png':
      case 'image/gif':
      case 'image/tiff':
      case 'image/webp':
        $exiftool_status = funcs_board_strip_metadata($file_path);
        if ($exiftool_status !== 0) {
          unlink($file_path);
          throw new AppException('funcs_board', 'execute_upload', "failed to strip metadata from file, exiftool status: {$exiftool_status}", SC_INTERNAL_ERROR);
        }
        break;
      // NOTE: these are allowed to fail, not fully supported by exiftool
      case 'image/bmp':
      case 'image/x-ms-bmp':
      case 'video/mp4':
      case 'video/webm':
        funcs_board_strip_metadata($file_path);
        break;
    }

    // generate thumbnail based on file extension
    switch ($file_info['mime']) {
      case 'image/jpeg':
      case 'image/pjpeg':
      case 'image/png':
      case 'image/gif':
      case 'image/bmp':
      case 'image/x-ms-bmp':
      case 'image/tiff':
      case 'image/webp':
      case 'application/pdf':
        $generated_thumb = funcs_board_generate_thumbnail($file_path, $spoiler, false, 'png', $thumb_file_path, $max_w, $max_h);
        $image_width = $generated_thumb['image_width'];
        $image_height = $generated_thumb['image_height'];
        $thumb_width = $generated_thumb['thumb_width'];
        $thumb_height = $generated_thumb['thumb_height'];
        break;
      case 'video/mp4':
      case 'video/webm':
        $ffprobe = FFMpeg\FFProbe::create();
        $video_duration = $ffprobe
          ->format($file_path)
          ->get('duration');

        $ffmpeg = FFMpeg\FFMpeg::create();
        $video = $ffmpeg->open($file_path);
        $video
          ->frame(FFMpeg\Coordinate\TimeCode::fromSeconds($video_duration / 4))
          ->save($thumb_file_path);

        $generated_thumb = funcs_board_generate_thumbnail($thumb_file_path, $spoiler, true, 'png', $thumb_file_path, $max_w, $max_h);
        $image_width = $generated_thumb['image_width'];
        $image_height = $generated_thumb['image_height'];
        $thumb_width = $generated_thumb['thumb_width'];
        $thumb_height = $generated_thumb['thumb_height'];
        break;
      case 'audio/mpeg':
      case 'audio/wav':
      case 'audio/x-wav':
      case 'audio/vnd.wave':
      case 'audio/flac':
      case 'audio/opus':
      case 'audio/ogg':
        $album_file_path = __PUBLIC__ . $album_dir . 'album_' . $file_name;
        $album_file_result = null;
        if ($file_info['mime'] === 'audio/mpeg') {
          $album_file_result = funcs_board_get_mp3_album_art($file_path, $album_file_path);
        } else {
          $album_file_result = funcs_board_get_audio_album_art($file_path, $album_file_path);
        }
       
        if ($album_file_result != null) {
          $album_file_name = 'album_' . $file_name . '.' . $album_file_result['ext'];
          $generated_thumb = funcs_board_generate_thumbnail($album_file_result['file_path'], $spoiler, true, 'png', $thumb_file_path, $max_w, $max_h);
          $image_width = $generated_thumb['image_width'];
          $image_height = $generated_thumb['image_height'];
          $thumb_width = $generated_thumb['thumb_width'];
          $thumb_height = $generated_thumb['thumb_height'];
        } else {
          $thumb_file_name = 'audio.png';
          $thumb_dir = '/static/';
          $image_width = 0;
          $image_height = 0;
          $thumb_width = 250;
          $thumb_height = 250;
        }
        break;
      case 'audio/x-mod':
      case 'audio/x-s3m':
        $thumb_file_name = 'mod.png';
        $thumb_dir = '/static/';
        $image_width = 0;
        $image_height = 0;
        $thumb_width = 250;
        $thumb_height = 250;
        break;
      case 'application/x-shockwave-flash':
        $file_meta = json_encode($file_info['meta']);
        $thumb_file_name = 'swf.png';
        $thumb_dir = '/static/';
        $image_width = $file_info['meta']['width'];
        $image_height = $file_info['meta']['height'];
        $thumb_width = 250;
        $thumb_height = 250;
        break;
      case 'application/x-tegaki':
        $tgk_info = funcs_board_read_tgk_header_meta($file_path);
        $tgk_png_file_name = 'tgk_' . $file_name . '.png';
        $tgk_png_file_path = __PUBLIC__ . $file_dir . $tgk_png_file_name;
        if (!funcs_board_move_upload($file_info['tgk_png_info']['tmp'], $tgk_png_file_path)) {
          throw new AppException('funcs_board', 'execute_upload', "failed to move the uploaded tmp file to a persistent location", SC_INTERNAL_ERROR);
        }
        $tgk_info['tgk_png_file'] = $file_dir . $tgk_png_file_name;
        $tgk_info['tgk_png_file_rendered'] = $file_dir . $tgk_png_file_name;
        $file_meta = json_encode($tgk_info);
        $image_width = (int) $tgk_info['canvas_width'];
        $image_height = (int) $tgk_info['canvas_height'];
        $generated_thumb = funcs_board_generate_thumbnail($tgk_png_file_path, $spoiler, false, 'png', $thumb_file_path, $max_w, $max_h);
        $thumb_width = $generated_thumb['thumb_width'];
        $thumb_height = $generated_thumb['thumb_height'];
        break;
      default:
        unlink($file_path);
        throw new AppException('funcs_board', 'execute_upload', "file MIME type unsupported: {$file_info['mime']}", SC_INTERNAL_ERROR);
    }
  } else {
    $file_name = $file_collisions[0]['file'];
    $file_dir = '';
    $file_hex = $file_collisions[0]['file_hex'];
    $file_size = $file_collisions[0]['file_size'];
    $file_size_formatted = $file_collisions[0]['file_size_formatted'];
    $file_mime = $file_collisions[0]['file_mime'];
    $file_meta = $file_collisions[0]['file_meta'];
    $image_width = $file_collisions[0]['image_width'];
    $image_height = $file_collisions[0]['image_height'];
    $thumb_file_name = $file_collisions[0]['thumb'];
    $thumb_dir = '';
    $thumb_width = $file_collisions[0]['thumb_width'];
    $thumb_height = $file_collisions[0]['thumb_height'];
    $album_dir = '';
    $album_file_name = $file_collisions[0]['audio_album'];
  }

  return [
    'file'                => $file_dir . $file_name,
    'file_rendered'       => $file_dir . $file_name,
    'file_hex'            => $file_hex,
    'file_original'       => $file_info['cli'],
    'file_size'           => $file_size,
    'file_size_formatted' => $file_size_formatted,
    'file_mime'           => $file_mime,
    'file_meta'           => isset($file_meta) ? $file_meta : null,
    'image_width'         => $image_width,
    'image_height'        => $image_height,
    'thumb'               => $thumb_dir . $thumb_file_name,
    'thumb_width'         => $thumb_width,
    'thumb_height'        => $thumb_height,
    'audio_album'         => isset($album_file_name) ? $album_dir . $album_file_name : null,
    'embed'               => 0
  ];
}

function funcs_board_read_tgk_header_meta(string $file_path): array {
  // read meta
  $file_handle = fopen($file_path, 'rb');
  if ($file_handle == false) {
    throw new AppException('funcs_board', 'funcs_board_read_tgk_header_meta', "file {$file_path} fopen failed", SC_INTERNAL_ERROR);
  }
  $tgk_header = fread($file_handle, 12);
  $tgk_meta = fread($file_handle, 21);
  fclose($file_handle);

  return array_merge(
    unpack(
      "A3magic/".
      "Ccompressed/".
      "Ndata_size/".
      "Ctegaki_version_major/".
      "Ctegaki_version_minor/".
      "Ctegaki_version_patch/".
      "Ctegaki_format_version/"
      ,
      $tgk_header,
      0
    ),
    unpack(
      "nmeta_size/".
      "Nstart_timestamp/".
      "Nend_timestamp/".
      "ncanvas_width/".
      "ncanvas_height/".
      "Cbg_color0/".
      "Cbg_color1/".
      "Cbg_color2/".
      "Ctool_color0/".
      "Ctool_color1/".
      "Ctool_color2/".
      "Ctool_id/"
      ,
      $tgk_meta,
      0
    ),
  );
}

/**
 * Auto-orients the image based on EXIF data
 */
function funcs_board_auto_orient(string $file_path): int {
  // check if convert is available
  $convert_output = '';
  $convert_status = 1;
  exec('convert -version', $convert_output, $convert_status);
  if ($convert_status !== 0) {
    throw new AppException('funcs_board', 'auto_orient', 'convert not installed', SC_INTERNAL_ERROR);
  }

  // execute convert to process the image
  $convert_output = '';
  $convert_status = 1;
  exec('convert ' . escapeshellarg($file_path) . ' -auto-orient ' . escapeshellarg($file_path), $convert_output, $convert_status);

  return $convert_status;
}

/**
 * Strips any metadata from input file using exiftool.
 */
function funcs_board_strip_metadata(string $file_path): int {
  // check if exiftool is available
  $exiftool_output = '';
  $exiftool_status = 1;
  exec('exiftool -ver', $exiftool_output, $exiftool_status);
  if ($exiftool_status !== 0) {
    throw new AppException('funcs_board', 'strip_metadata', 'exiftool not installed', SC_INTERNAL_ERROR);
  }

  // execute exiftool to strip any metadata
  $exiftool_output = '';
  $exiftool_status = 1;
  exec('exiftool -All= -overwrite_original_in_place -m ' . escapeshellarg($file_path), $exiftool_output, $exiftool_status);

  return $exiftool_status;
}

/**
 * Generates a thumbnail from input file.
 */
function funcs_board_generate_thumbnail(string $file_path, bool $spoiler, bool $player, string $thumb_ext, string $thumb_path, int $thumb_width, int $thumb_height): array {
  $file_ext_pathinfo = pathinfo($file_path, PATHINFO_EXTENSION);
  
  $image = null;
  if ($file_ext_pathinfo === 'pdf') {
    $image = new Imagick($file_path . '[0]'); // NOTE: load 1st page only
    $image->setImageBackgroundColor('#FFFFFF');
    $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
  } else {
    $image = new Imagick($file_path . '[0-9]'); // NOTE: load frames 0-9 (10 frames max)

    if ($file_ext_pathinfo === 'gif') {
      $image = $image->coalesceImages();
      if ($image->count() > 1) {
        $image->next();
        $image = $image->current();
      }
    }
  }

  $image_width = $image->getImageWidth();
  $image_height = $image->getImageHeight();

  // re-calculate thumb dims
  $width_ratio = $thumb_width / $image_width;
  $height_ratio = $thumb_height / $image_height;
  $scale_factor = min($width_ratio, $height_ratio);
  $thumb_width = floor($image_width * $scale_factor);
  $thumb_height = floor($image_height * $scale_factor);

  $image->thumbnailImage($thumb_width, $thumb_height);
  $image->setImagePage($thumb_width, $thumb_height, 0, 0);
  if ($spoiler) {
    $image->gaussianBlurImage(32, 16);
    $image->modulateImage(50.0, 50.0, 100.0);
    $image_spoiler = new Imagick(__PUBLIC__ . '/static/spoiler.png');
    $image_spoiler_x = 0.5 * ($thumb_width - $image_spoiler->getImageWidth());
    $image_spoiler_y = 0.5 * ($thumb_height - $image_spoiler->getImageHeight());
    $image->compositeImage($image_spoiler, Imagick::COMPOSITE_ATOP, (int) $image_spoiler_x, (int) $image_spoiler_y);
  }
  if ($player) {
    $image_player = new Imagick(__PUBLIC__ . '/static/player.png');
    $image_player_x = 0.5 * ($thumb_width - $image_player->getImageWidth());
    $image_player_y = 0.5 * ($thumb_height - $image_player->getImageHeight());
    $image->compositeImage($image_player, Imagick::COMPOSITE_ATOP, (int) $image_player_x, (int) $image_player_y);
  }
  $image->setImageFormat($thumb_ext);
  $image->writeImage($thumb_path);
  
  return [
    'image_width'   => $image_width,
    'image_height'  => $image_height,
    'thumb_width'   => $thumb_width,
    'thumb_height'  => $thumb_height
  ];
}

/**
 * Extracts album art from input AUDIO file metadata.
 */
function funcs_board_get_audio_album_art(string $file_path, string $output_path): ?array {
  // check if ffmpeg is available
  $ffmpeg_output = '';
  $ffmpeg_status = 1;
  exec('ffmpeg -version', $ffmpeg_output, $ffmpeg_status);
  if ($ffmpeg_status !== 0) {
    throw new AppException('funcs_board', 'get_audio_album_art', 'ffmepg not installed', SC_INTERNAL_ERROR);
  }

  // execute ffmpeg to extract album art data
  $output_path .= ".png";
  $cmd = "ffmpeg -i " . escapeshellarg($file_path) . " -pix_fmt rgb8 -vf 'scale=300:-1' -an  " . escapeshellarg($output_path);
  $stdout = $res_code = null;
  exec($cmd, $stdout, $res_code);

  if (!file_exists($output_path)) {
    return null;
  } else if ($res_code !== 0) {
    unlink($output_path);
    return null;
  }

  return [
    'ext' => 'png',
    'file_path' => $output_path,
  ];
}

/**
 * Extracts album art (jpg or png) from input MP3 file metadata.
 */
function funcs_board_get_mp3_album_art(string $file_path, string $output_path): ?array {
  // get file info
  $get_id3 = new getID3;
  $id3_info = $get_id3->analyze($file_path);

  // extract album art data
  $album_mime = null;
  $album_path = null;
  $album_ext = null;
  if (isset($id3_info['comments']['picture'][0])) {
    $album_mime = $id3_info['comments']['picture'][0]['image_mime'];
    switch ($album_mime) {
      case 'image/jpeg':
      case 'image/pjpeg':
        $album_ext = 'jpg';
        break;
      case 'image/png':
        $album_ext = 'png';
        break;
      default:
        break;
    }

    if ($album_ext != null) {
      $album_data = $id3_info['comments']['picture'][0]['data'];
      $album_path = "{$output_path}.{$album_ext}";
      if (!file_put_contents($album_path, $album_data)) {
        return null;
      }
    }
  }

  if ($album_path == null) {
    return null;
  }

  return [
    'ext' => $album_ext,
    'file_path' => $album_path,
  ];
}

/**
 * Copies video container streams to a new container.
 */
function funcs_board_video_copy_codec(string $file_path, string $target_ext): ?string {
  // check if ffmpeg is available
  $ffmpeg_output = '';
  $ffmpeg_status = 1;
  exec('ffmpeg -version', $ffmpeg_output, $ffmpeg_status);
  if ($ffmpeg_status !== 0) {
    throw new AppException('funcs_board', 'video_copy_codec', 'ffmepg not installed', SC_INTERNAL_ERROR);
  }

  // execute ffmpeg to copy codec data
  $output_path = $file_path . '.' . $target_ext;
  $cmd = 'ffmpeg -i ' . escapeshellarg($file_path) . ' -codec copy ' . escapeshellarg($output_path);
  $stdout = $res_code = null;
  exec($cmd, $stdout, $res_code);
  
  if (!file_exists($output_path)) {
    return null;
  } else if ($res_code !== 0) {
    unlink($output_path);
    return null;
  }

  return $output_path;
}

function funcs_board_execute_embed(string $url, array $embed_types, int $max_w = 250, int $max_h = 250): ?array {
  // parse embed URL
  $url_parsed = parse_url($url);

  // validate host
  if (!array_key_exists($url_parsed['host'], $embed_types)) {
    throw new AppException('funcs_board', 'execute_embed', "embed url host unsupported: {$url_parsed['host']}", SC_INTERNAL_ERROR);
  }

  $embed_type = $embed_types[$url_parsed['host']];

  // fetch data
  $curl = curl_init();
  curl_setopt($curl, CURLOPT_URL, $embed_type . $url);
  curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
  $response = curl_exec($curl);
  curl_close($curl);
  $response_json = json_decode($response, true);

  // validate and save thumbnail
  $thumb_url = $response_json['thumbnail_url'] ?? null;
  if ($thumb_url !== null) {
    $thumb_url_parsed = parse_url($thumb_url);
    $thumb_host = $thumb_url_parsed['host'] ?? '';
    $thumb_ip = gethostbyname($thumb_host);
    if (filter_var($thumb_ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
      throw new AppException('funcs_board', 'execute_embed', "embed thumbnail url resolves to a private or reserved IP address", SC_BAD_REQUEST);
    }
  }
  $thumb_file_name_tmp = time() . substr(microtime(), 2, 3);
  $thumb_dir_tmp = sys_get_temp_dir() . '/';
  $thumb_file_path_tmp = $thumb_dir_tmp . $thumb_file_name_tmp;
  file_put_contents($thumb_file_path_tmp, funcs_common_url_get_contents($thumb_url));

  // process thumbnail
  $thumb_file_name = 'thumb_' . $thumb_file_name_tmp . '.png';
  $thumb_dir = '/src/';
  $thumb_file_path = __PUBLIC__ . $thumb_dir . $thumb_file_name;
  $generated_thumb = funcs_board_generate_thumbnail($thumb_file_path_tmp, false, true, 'png', $thumb_file_path, $max_w, $max_h);
  $image_width = $generated_thumb['image_width'];
  $image_height = $generated_thumb['image_height'];
  $thumb_width = $generated_thumb['thumb_width'];
  $thumb_height = $generated_thumb['thumb_height'];

  return [
    'file'                => $response_json['html'],
    'file_rendered'       => rawurlencode($response_json['html']),
    'file_hex'            => funcs_common_clean_field($url),
    'file_original'       => funcs_common_clean_field($response_json['title']),
    'file_size'           => null,
    'file_size_formatted' => null,
    'file_mime'           => null,
    'file_meta'           => $response,
    'image_width'         => $image_width,
    'image_height'        => $image_height,
    'thumb'               => $thumb_dir . $thumb_file_name,
    'thumb_width'         => $thumb_width,
    'thumb_height'        => $thumb_height,
    'audio_album'         => null,
    'embed'               => 1
  ];
}

/**
 * Creates a new hide object.
 */
function funcs_board_create_hide(string $session_id, string $board_id, int $post_id): array {
  return [
    'session_id' => $session_id,
    'board_id'   => $board_id,
    'post_id'    => $post_id,
    'timestamp'  => time()
  ];
}

/**
 * Creates a new pin object.
 */
function funcs_board_create_pin(string $session_id, string $board_id, int $post_id): array {
  return [
    'session_id' => $session_id,
    'board_id'   => $board_id,
    'post_id'    => $post_id,
    'timestamp'  => time()
  ];
}

/**
 * Validates report form fields based on a set of simple validation rules, throws on errors.
 */
function funcs_board_validate_report(array $input, array $types) {
  if (!isset($input['type'])) {
    throw new AppException('funcs_report', 'validate_fields', 'required field type is NULL', SC_BAD_REQUEST);
  }

  if (!array_key_exists($input['type'], $types)) {
    throw new AppException('funcs_report', 'validate_fields', "field type value {$input['type']} is invalid", SC_BAD_REQUEST);
  }

  if (isset($input['reason']) && mb_strlen($input['reason']) > 500) {
    throw new AppException('funcs_report', 'validate_fields', 'field reason exceeds maximum length', SC_BAD_REQUEST);
  }
}

/**
 * Creates a new report object.
 */
function funcs_board_create_report(string $ip, string $board_id, int $post_id, int $type, array $types, string $reason = ''): array {
  return [
    'ip'        => $ip,
    'timestamp' => time(),
    'board_id'  => $board_id,
    'post_id'   => $post_id,
    'type'      => $types[$type],
    'reason'    => $reason
  ];
}

/**
 * Returns true if the file (or embed) of a post can be deleted while the post is kept: always for replies, for threads
 * only on boards that allow threads without a file or an embed (nofileok).
 */
function funcs_board_can_delete_file_only(array $board_cfg, array $post): bool {
  return $post['parent_id'] !== null || $board_cfg['nofileok'] === true;
}

/**
 * Returns the catalog sort orders, keyed by the value of the ?sort= query parameter, the first one is the default.
 *
 * Each sort order has:
 * - label: translation key of the name of the sort order
 * - order_by: SQL of the ORDER BY clause, see select_catalog_threads()
 * - stickied_first: true if stickied threads are listed first
 *
 * NOTE: returned by reference so funcs_board_register_catalog_sort() can add to it.
 */
function &funcs_board_catalog_sorts(): array {
  static $sorts = [
    'bump'  => ['label' => 'catalog.sort.bump',  'order_by' => 't.bumped DESC',                                           'stickied_first' => true],
    'new'   => ['label' => 'catalog.sort.new',   'order_by' => 't.timestamp DESC',                                        'stickied_first' => false],
    'old'   => ['label' => 'catalog.sort.old',   'order_by' => 't.timestamp ASC, t.post_id ASC',                          'stickied_first' => false],
    'many'  => ['label' => 'catalog.sort.many',  'order_by' => 't.replies_n DESC',                                        'stickied_first' => false],
    'few'   => ['label' => 'catalog.sort.few',   'order_by' => 't.replies_n ASC',                                         'stickied_first' => false],
    'speed' => ['label' => 'catalog.sort.speed', 'order_by' => 't.replies_n / GREATEST(UNIX_TIMESTAMP() - t.timestamp, 1) DESC', 'stickied_first' => false],
  ];

  return $sorts;
}

/**
 * Adds a catalog sort order, e.g. from a plugin, see funcs_board_catalog_sorts().
 *
 * NOTE: $order_by is put into the query as is, it must never contain user input.
 */
function funcs_board_register_catalog_sort(string $key, string $label, string $order_by, bool $stickied_first = false): void {
  if (!preg_match('/^[a-z0-9_]{1,32}$/', $key)) {
    throw new InvalidArgumentException("invalid catalog sort key '{$key}'");
  }

  $sorts = &funcs_board_catalog_sorts();
  if (isset($sorts[$key])) {
    throw new InvalidArgumentException("catalog sort '{$key}' already exists");
  }

  $sorts[$key] = ['label' => $label, 'order_by' => $order_by, 'stickied_first' => $stickied_first];
}

/**
 * Returns the key of a catalog sort order from user input, the default sort order if the input is not a sort order.
 */
function funcs_board_catalog_sort_key(mixed $input): string {
  $sorts = funcs_board_catalog_sorts();
  return is_string($input) && isset($sorts[$input]) ? $input : array_key_first($sorts);
}

/**
 * Marks the threads of a board that are pushed past its max_threads for deletion, they are deleted expire_after seconds
 * later. Stickied threads are never marked. Returns the number of threads marked.
 */
function funcs_board_mark_threads(array $board_cfg): int {
  $max_threads = (int) ($board_cfg['max_threads'] ?? 0);
  if ($max_threads <= 0) {
    return 0;
  }

  // NOTE: 100 threads at a time, each new thread pushes out at most one thread
  $threads = select_active_threads_past_offset($board_cfg['id'], $max_threads, 100);
  $ids = array_column(array_filter($threads, fn(array $thread) => (int) $thread['stickied'] === 0), 'id');

  return mark_threads_expires($ids, time() + (int) $board_cfg['expire_after']);
}

/**
 * Deletes the threads of a board whose deletion time has passed, returns the number of threads deleted.
 *
 * NOTE: called when someone posts on the board, until then expired threads are still shown.
 */
function funcs_board_delete_expired_threads(string $board_id): int {
  $deleted = 0;

  foreach (select_expired_threads($board_id, time(), 100) as $thread) {
    foreach (funcs_common_delete_post($thread['board_id'], $thread['post_id']) as $warning) {
      error_log("board: delete expired thread: {$warning}");
    }

    insert_post_history($thread['board_id'], $thread['post_id'], null, PostEvent::Expired->value);
    $deleted++;
  }

  return $deleted;
}

/**
 * Formats a duration in seconds in the largest unit that divides it evenly, days are used from 2 days onwards.
 */
function funcs_board_format_duration(int $seconds): string {
  if ($seconds >= 2 * 86400 && $seconds % 86400 === 0) {
    return __('time.days', ['count' => intdiv($seconds, 86400)]);
  }

  foreach (['hours' => 3600, 'minutes' => 60] as $unit => $unit_seconds) {
    if ($seconds >= $unit_seconds && $seconds % $unit_seconds === 0) {
      return __("time.{$unit}", ['count' => intdiv($seconds, $unit_seconds)]);
    }
  }

  return __('time.seconds', ['count' => $seconds]);
}
