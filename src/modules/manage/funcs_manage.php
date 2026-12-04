<?php

require_once __ROOT__ . '/common/config.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/models/post_history.php';
require_once __ROOT__ . '/core/integrations/file_scanner.php';
require_once __ROOT__ . '/core/post_filter.php';
require_once __ROOT__ . '/core/config_access.php';

use minichan\core\ConfigAccess;
use minichan\core\ConfigAccessRepository;
use minichan\core\ConfigKey;
use minichan\core\ConfigRepository;
use minichan\core\ConfigSchema;
use minichan\core\ConfigScope;
use minichan\core\ConfigStore;
use minichan\core\ConfigType;
use minichan\core\PostFilter;
use minichan\core\PostFilterAction;
use minichan\core\integrations\BannedContentType;
use minichan\core\integrations\BannedMediaType;
use minichan\core\integrations\FileScannerClient;
use minichan\core\integrations\FileScannerException;
use minichan\models\PostEvent;

/**
 * Inserts a message to the management log.
 */
function funcs_manage_log(string $message) {
  $username = isset($_SESSION['mb_username']) ? $_SESSION['mb_username'] : null;

  if ($username == null) {
    return;
  }

  insert_log(time(), $_SESSION['mb_username'], $message);
}

/**
 * Checks user login credentials and on success assigns session variables.
 */
function funcs_manage_login(array $account, string $password): bool {
  // reject if passwords do not match
  if (funcs_common_verify_password($password, $account['password']) !== TRUE) {
    return false;
  }

  // reject disabled or otherwise inactive accounts
  if (!funcs_common_is_active_role($account['role'])) {
    return false;
  }

  // set session variables
  $_SESSION['mb_username'] = $account['username'];
  $_SESSION['mb_role'] = $account['role'];

  funcs_manage_log('Logged in');

  return true;
}

/**
 * Re-validates the logged in account against the database.
 */
function funcs_manage_refresh_session(): void {
  if (!isset($_SESSION['mb_username'])) {
    unset($_SESSION['mb_role']);
    return;
  }

  $account = select_account($_SESSION['mb_username']);
  if (!$account || !funcs_common_is_active_role($account['role'])) {
    unset($_SESSION['mb_username'], $_SESSION['mb_role']);
    return;
  }

  $_SESSION['mb_role'] = $account['role'];
}

/**
 * Destroys user session variables.
 */
function funcs_manage_logout(): bool {
  funcs_manage_log('Logged out');

  // destroy session variables and return success code
  return session_unset();
}

/**
 * Imports data from another MySQL/MariaDB database.
 */
function funcs_manage_import(array $params): string {
  // handle each table type separately
  $inserted = 0;
  $warnings = [];
  switch ($params['table_type']) {
    case MB_IMPORT_TINYIB_ACCOUNTS:
      // execute import
      $inserted = insert_import_accounts_tinyib($params, $params['table_name']);
      break;
    case MB_IMPORT_TINYIB_POSTS:
      // validate params
      if (!array_key_exists($params['board_id'], funcs_common_get_boards())) {
        $warnings[] = "Target BOARD id '{$params['board_id']}' not found";
      } else {
        // init auto increment table
        init_post_auto_increment($params['board_id']);
  
        // execute import
        $inserted = insert_import_posts_tinyib($params, $params['table_name'], $params['board_id']);
  
        // refresh auto increment table
        refresh_post_auto_increment($params['board_id']);
      }
      break;
    default:
      $warnings[] = "Unsupported table_type '{$params['table_type']}'";
      break;
  }

  // collect warnings
  $warnings = implode('<br>  - ', $warnings);

  $status = "Imported {$inserted} rows to /{$params['board_id']}/ from source db {$params['db_name']} & table {$params['table_name']}";
  if (strlen($warnings) > 0) {
    $status .= "<br>Warnings:<br>- {$warnings}";
  }
  funcs_manage_log($status);
  return $status;
}

/**
 * Rebuilds all data in the database.
 */
function funcs_manage_rebuild(array $params): string {
  // get board config
  $board_cfg = funcs_common_get_board_cfg($params['board_id']);

  // select posts
  $posts = select_rebuild_posts($params['board_id']);

  // rebuild each post
  $processed = 0;
  $total = count($posts);
  $warnings = [];
  foreach ($posts as &$post) {
    // process fields
    $name = funcs_board_default_name($board_cfg, $post['name'], $post['tripcode']);
    $email = $post['email'];
    $message = $post['message'];
    
    // do extra cleanup for imported data because of raw HTML
    if ($post['imported']) {
      $name = funcs_common_clean_field($name);
      $email = funcs_common_clean_field($email);
      $message = strip_tags($message);
      $message = htmlspecialchars_decode($message, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
    }

    // render an empty message as the default message of the board, like an empty name
    $message = funcs_board_default_message($board_cfg, $message);

    // re-generate hashed ID
    $hashid = null;
    if (isset($board_cfg['hashid_salt']) && strlen($board_cfg['hashid_salt']) >= 2) {
      $hashid = funcs_common_generate_hashid($post['salt'], $post['ip_str'], $board_cfg['hashid_salt']);
    }

    // set nameblock country code if flags enabled OR country code is T1/VPN
    $country = $post['country'];
    $country_nb = null;
    if ($board_cfg['flags'] == true || $country === 't1' || $country === 'vpn') {
      $country_nb = $country;
    }

    // render nameblock and message
    $nameblock = funcs_board_render_nameblock($name, $post['tripcode'], $email, $hashid, $country_nb, $post['role'], $post['timestamp']);
    $message = funcs_board_render_message($params['board_id'], $post['parent_id'], $message, $board_cfg['truncate']);

    // render file
    $file = $post['file'];
    if ($post['embed'] === 1) {
      $file = rawurlencode($file);
    }

    // update post
    $rebuild_post = [
      'post_id' => $post['post_id'],
      'board_id' => $post['board_id'],
      'message_rendered' => $message['rendered'],
      'message_truncated' => $message['truncated'],
      'nameblock' => $nameblock,
      'file_rendered' => $file
    ];
    if (!update_rebuild_post($rebuild_post)) {
      $warnings[] = "Failed to rebuild post /{$post['board_id']}/{$post['post_id']}/";
    }

    $processed++;
  }

  // collect warnings
  $warnings = implode('<br>  - ', $warnings);

  $status = "Rebuilt {$processed}/{$total} posts in /{$params['board_id']}/";
  if (strlen($warnings) > 0) {
    $status .= "<br>Warnings:<br>- {$warnings}";
  }
  funcs_manage_log($status);
  return $status;
}

/**
 * Deletes all selected posts from filesystem and database.
 */
function funcs_manage_delete(array $select): string {
  // delete each post and replies
  $processed = 0;
  $warnings = [];
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);

    $post = select_post($selected_board_id, $selected_post_id);

    // delete post and replies, files, etc...
    $warnings = array_merge($warnings, funcs_common_delete_post($selected_board_id, $selected_post_id));
    $processed++;

    // record post history after deletion
    if ($post != null) {
      insert_post_history($selected_board_id, $selected_post_id, $post['parent_id'], PostEvent::DeletedAdmin->value);
    }
  }

  // collect warnings
  $warnings = implode('<br>  - ', $warnings);

  $status = "Deleted {$processed} posts";
  if (strlen($warnings) > 0) {
    $status .= "<br>Warnings:<br>- {$warnings}";
  }
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_ban(array $select, int $duration, string $reason, bool $capture = false, ?int $prefix = null, bool $network = false): string {
  // escape reason HTML entities
  $reason = funcs_common_clean_field($reason);

  // ban each poster
  $processed = 0;
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);

    // load the post if we need it for a preview capture or range resolution
    $post = null;
    if ($capture || $prefix !== null || $network) {
      $post = select_post($selected_board_id, $selected_post_id);
    }

    // resolve an explicit ip range for subnet / network (WHOIS) bans
    $ip_start = null;
    $ip_end = null;
    $comment = null;
    if (($prefix !== null || $network) && $post && !empty($post['ip'])) {
      $poster_ip = @inet_ntop($post['ip']);
      if ($poster_ip !== false) {
        $range = $network
          ? funcs_common_rdap_lookup($poster_ip)
          : funcs_common_parse_ip_range("{$poster_ip}/{$prefix}");
        if ($range !== null) {
          $ip_start = $range['start'];
          $ip_end = $range['end'];

          // store the WHOIS network name / owner as the ban comment
          if (!empty($range['name'])) {
            $comment = funcs_common_clean_field($range['name']);
          }
        }
      }
    }

    // build post preview for the ban record if capture is enabled
    $post_preview = null;
    if ($capture && $post) {
      // copy thumbnail to /src/bans/ so it survives post deletion
      $thumb = null;
      if (!empty($post['thumb'])) {
        if (str_contains($post['thumb'], '/static/')) {
          $thumb = $post['thumb'];
        } else {
          $bans_dir = __PUBLIC__ . '/src/bans';
          if (!is_dir($bans_dir)) {
            mkdir($bans_dir, 0755, true);
          }
          $ext = pathinfo($post['thumb'], PATHINFO_EXTENSION);
          $ban_thumb_name = "ban_{$post['board_id']}_{$post['post_id']}_" . time() . ".{$ext}";
          $ban_thumb_path = $bans_dir . '/' . $ban_thumb_name;
          $src_path = __PUBLIC__ . $post['thumb'];
          if (is_file($src_path) && copy($src_path, $ban_thumb_path)) {
            $thumb = '/src/bans/' . $ban_thumb_name;
          }
        }
      }

      $post_preview = [
        'subject'          => $post['subject'],
        'nameblock'        => $post['nameblock'],
        'message_rendered' => $post['message_rendered'],
        'thumb'            => $thumb,
        'thumb_width'      => $thumb !== null ? $post['thumb_width'] : null,
        'thumb_height'     => $thumb !== null ? $post['thumb_height'] : null,
      ];
    }

    // ban poster by board id and post id
    $processed += ban_poster_by_post_id($selected_board_id, $selected_post_id, $duration, $reason, $post_preview, $ip_start, $ip_end, $comment);

    // delete remaining reports
    delete_reports_by_post_id($selected_board_id, $selected_post_id);
  }

  $status = "Banned {$processed} posters";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_create_ban(string $ip_or_cidr, int $duration, string $reason, string $comment = ''): string {
  // parse the supplied single ip or CIDR range
  $range = funcs_common_parse_ip_range($ip_or_cidr);
  if ($range === null) {
    return "Invalid IP address or CIDR range: {$ip_or_cidr}";
  }

  // escape reason / comment HTML entities
  $reason = funcs_common_clean_field($reason);
  $comment = $comment !== '' ? funcs_common_clean_field($comment) : null;

  // insert the ban
  insert_ban($range['start'], $range['end'], $duration, $reason, $comment);

  $is_range = $range['start'] !== $range['end'];

  // log without the banned ip address
  funcs_manage_log($is_range ? 'Created range ban' : 'Created ban');

  // only reveal the actual ip / range to superadmins, redacted otherwise
  if (funcs_common_get_role() !== MB_ROLE_SUPERADMIN) {
    return $is_range ? 'Banned range' : 'Banned IP';
  }

  return $is_range
    ? "Banned range {$range['start']} - {$range['end']}"
    : "Banned {$range['start']}";
}

function funcs_manage_edit_ban(int $id, int $duration, string $reason, string $comment = ''): string {
  // get the existing ban
  $ban = select_ban_by_id($id);
  if (!$ban) {
    return "Ban #{$id} not found";
  }

  // escape reason / comment HTML entities
  $reason = funcs_common_clean_field($reason);
  $comment = $comment !== '' ? funcs_common_clean_field($comment) : null;

  // update the ban (expire is recomputed from now + duration)
  update_ban([
    'id' => $id,
    'timestamp' => time(),
    'expire' => time() + $duration,
    'reason' => $reason,
    'comment' => $comment
  ]);

  $status = "Updated ban #{$id}";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_delete_ban(int $id): string {
  // get the existing ban
  $ban = select_ban_by_id($id);
  if (!$ban) {
    return "Ban #{$id} not found";
  }

  // delete the captured thumbnail (if any) before removing the ban
  if (!empty($ban['post_thumb'])) {
    funcs_common_delete_ban_thumbs([$ban['post_thumb']]);
  }

  // delete the ban
  delete_ban($id);

  $status = "Deleted ban #{$id}";
  funcs_manage_log($status);
  return $status;
}

/**
 * Validates a new account password, returns an error message or null if valid.
 */
function funcs_manage_validate_password(string $password, string $password_confirm): ?string {
  // bcrypt only uses the first 72 bytes
  if (strlen($password) < 8 || strlen($password) > 72) {
    return 'Password must be 8-72 characters';
  }

  if (!hash_equals($password, $password_confirm)) {
    return 'Passwords do not match';
  }

  return null;
}

function funcs_manage_create_account(string $username, int $role, string $password, string $password_confirm): string {
  // restrict usernames to a safe charset, they are rendered in the accounts list and logs
  if (preg_match('/\A[A-Za-z0-9_.-]{2,75}\z/', $username) !== 1) {
    return 'Username must be 2-75 characters of A-Z, a-z, 0-9, _ . -';
  }

  if (!in_array($role, [MB_ROLE_SUPERADMIN, MB_ROLE_ADMIN, MB_ROLE_MODERATOR, MB_ROLE_DISABLED], true)) {
    return "Invalid role {$role}";
  }

  $password_error = funcs_manage_validate_password($password, $password_confirm);
  if ($password_error !== null) {
    return $password_error;
  }

  // usernames are unique case-insensitively (utf8mb4_unicode_ci), so this also catches case variants
  if (select_account($username)) {
    return 'Username is already taken';
  }

  $id = insert_account($username, funcs_common_hash_password($password), $role);

  // log without the username, logs are visible to all staff
  $status = "Created account #{$id}";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_edit_account(int $id, ?int $role, string $password, string $password_confirm): string {
  // get the existing account
  $account = select_account_by_id($id);
  if (!$account) {
    return "Account #{$id} not found";
  }

  $changes = [];

  // role change
  if ($role !== null && $role !== $account['role']) {
    if (!in_array($role, [MB_ROLE_SUPERADMIN, MB_ROLE_ADMIN, MB_ROLE_MODERATOR, MB_ROLE_DISABLED], true)) {
      return "Invalid role {$role}";
    }

    if ($account['username'] === ($_SESSION['mb_username'] ?? null)) {
      return 'You cannot change the role of your own account';
    }

    $account['role'] = $role;
    $changes[] = 'role';
  }

  // password change
  if ($password !== '' || $password_confirm !== '') {
    $password_error = funcs_manage_validate_password($password, $password_confirm);
    if ($password_error !== null) {
      return $password_error;
    }

    $account['password'] = funcs_common_hash_password($password);
    $changes[] = 'password';
  }

  if (count($changes) === 0) {
    return "No changes to account #{$id}";
  }

  // update the account (lastactive is kept as is)
  if (update_account($account) !== TRUE) {
    throw new \AppException('funcs_manage', 'edit_account', "failed to update account #{$id}", SC_INTERNAL_ERROR);
  }

  // log without the username, logs are visible to all staff
  $status = "Updated account #{$id} (" . implode(', ', $changes) . ")";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_approve(array $select): string {
  // delete each report
  $processed = 0;
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);

    // delete all reports by board id and post id
    $processed += delete_reports_by_post_id($selected_board_id, $selected_post_id);
  }

  $status = "Approved {$processed} reports";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_toggle_lock(array $select): string {
  // lock/unlock each post
  $processed = 0;
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);

    // lock/unlock all posts by board id and post id
    $processed += toggle_post_locked($selected_board_id, $selected_post_id);
  }

  $status = "Toggled lock state for {$processed} posts";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_toggle_sticky(array $select): string {
  // sticky/unsticky each post
  $processed = 0;
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);

    // sticky/unsticky all posts by board id and post id
    $processed += toggle_post_stickied($selected_board_id, $selected_post_id);
  }

  $status = "Toggled sticky state for {$processed} posts";
  funcs_manage_log($status);
  return $status;
}

/**
 * Marks the selected threads for deletion (deleted after the expire_after of their board), or unmarks them if they are
 * already marked. Unmarked threads can be bumped again, replies made while a thread was marked do not bump it.
 */
function funcs_manage_toggle_expire(array $select): string {
  $processed = 0;
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1] ?? 0);

    // mark/unmark the thread, replies are skipped
    $board_cfg = funcs_common_get_board_cfg($selected_board_id);
    $processed += toggle_post_expires($selected_board_id, $selected_post_id, time() + $board_cfg['expire_after']);
  }

  $status = "Toggled deletion mark for {$processed} threads";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_edit_post(array $input): string {
  // fetch existing post
  $post = select_post($input['board_id'], $input['post_id']);
  if (!$post) {
    throw new \AppException('funcs_manage', 'edit_post', "post /{$input['board_id']}/{$input['post_id']}/ not found", SC_NOT_FOUND);
  }

  // get board config
  $board_cfg = funcs_common_get_board_cfg($input['board_id']);

  // use the default subject and message of the board if empty, like the default name
  $input['subject'] = funcs_board_default_subject($board_cfg, $input['subject']);
  $input['message'] = funcs_board_default_message($board_cfg, $input['message']);

  // render message
  $message = funcs_board_render_message($input['board_id'], $post['parent_id'], $input['message'], $board_cfg['truncate']);
  if (empty($input['silent'])) {
    $notice_text = funcs_common_clean_field($input['notice'] ?? '');
    $notice = strlen($notice_text) > 0
      ? '<br><br><span class="edited">(POST EDITED BY A MODERATOR: ' . $notice_text . ')</span>'
      : '<br><br><span class="edited">(POST EDITED BY A MODERATOR)</span>';
    $message['rendered'] .= $notice;
    if (isset($message['truncated'])) {
      $message['truncated'] .= $notice;
    }
  }

  // re-generate hashed ID
  $hashid = null;
  if (isset($board_cfg['hashid_salt']) && strlen($board_cfg['hashid_salt']) >= 2) {
    $ip_str = inet_ntop($post['ip']);
    $hashid = funcs_common_generate_hashid($post['salt'], $ip_str, $board_cfg['hashid_salt']);
  }

  // set nameblock country code if flags enabled OR country code is T1/VPN
  $country_nb = null;
  if ($board_cfg['flags'] == true || $post['country'] === 't1' || $post['country'] === 'vpn') {
    $country_nb = $post['country'];
  }

  // clean name, use board default if empty
  $name = funcs_board_default_name($board_cfg, funcs_common_clean_field($input['name']), $post['tripcode']);
  $email = funcs_common_clean_field($input['email']);

  // render nameblock
  $nameblock = funcs_board_render_nameblock($name, $post['tripcode'], $email, $hashid, $country_nb, $post['role'], $post['timestamp']);

  // update post
  $update = [
    'board_id' => $input['board_id'],
    'post_id' => $input['post_id'],
    'name' => $name,
    'email' => $email,
    'subject' => funcs_common_clean_field($input['subject']),
    'message' => $input['message'],
    'message_rendered' => $message['rendered'],
    'message_truncated' => $message['truncated'],
    'nameblock' => $nameblock,
  ];
  if (!update_edit_post($update)) {
    throw new \AppException('funcs_manage', 'edit_post', "failed to update post /{$input['board_id']}/{$input['post_id']}/", SC_INTERNAL_ERROR);
  }

  // handle file deletion
  $warnings = [];
  if (isset($input['delfile']) && $input['delfile'] && strlen($post['file'] ?? '') > 0) {
    $warnings = funcs_common_delete_post_files($post);

    if (!clear_post_files($input['board_id'], $input['post_id'])) {
      $warnings[] = "Failed to clear file columns";
    }
  }

  $status = "Edited post /{$input['board_id']}/{$input['post_id']}/";
  if (count($warnings) > 0) {
    $status .= "<br>Warnings:<br>- " . implode('<br>- ', $warnings);
  }
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_move_thread(string $src_board_id, int $thread_id, string $dst_board_id): string {
  // validate boards
  $src_cfg = funcs_common_get_board_cfg($src_board_id);
  $dst_cfg = funcs_common_get_board_cfg($dst_board_id);
  if ($src_board_id === $dst_board_id) {
    throw new \AppException('funcs_manage', 'move_thread', 'source and destination boards are the same', SC_BAD_REQUEST);
  }

  // fetch thread posts ordered by post_id ASC
  $posts = select_thread_posts_for_move($src_board_id, $thread_id);
  if (!$posts || count($posts) === 0) {
    throw new \AppException('funcs_manage', 'move_thread', "thread /{$src_board_id}/{$thread_id}/ not found", SC_NOT_FOUND);
  }

  // verify first post is OP
  if ($posts[0]['parent_id'] !== null) {
    throw new \AppException('funcs_manage', 'move_thread', "post /{$src_board_id}/{$thread_id}/ is not a thread", SC_BAD_REQUEST);
  }

  // generate new IDs on destination board
  init_post_auto_increment($dst_board_id);
  $id_map = [];
  foreach ($posts as $post) {
    $id_map[$post['post_id']] = generate_post_auto_increment($dst_board_id);
  }
  $new_op_id = $id_map[$thread_id];

  // rewrite raw messages and prepare posts for reinsertion
  foreach ($posts as &$post) {
    $post['message'] = funcs_manage_rewrite_message_references($post['message'], $src_board_id, $id_map);
  }
  unset($post);

  // perform move in transaction
  $dbh = get_db_handle();
  $dbh->beginTransaction();
  try {
    // save original hides
    $hides = select_hides_by_parent_id($src_board_id, $thread_id);

    // delete originals, ditch reports
    delete_hides_by_parent_id($src_board_id, $thread_id);
    delete_reports_by_parent_id($src_board_id, $thread_id);
    delete_thread_posts($src_board_id, $thread_id);

    // insert on destination board
    foreach ($posts as $post) {
      $new_post_id = $id_map[$post['post_id']];
      $new_parent_id = ($post['parent_id'] === null) ? null : $new_op_id;

      // re-render message for destination board context
      $message = funcs_board_render_message($dst_board_id, $new_parent_id, funcs_board_default_message($dst_cfg, $post['message']), $dst_cfg['truncate']);

      // re-generate hashid with destination board's salt
      $hashid = null;
      if (isset($dst_cfg['hashid_salt']) && strlen($dst_cfg['hashid_salt']) >= 2) {
        $hashid = funcs_common_generate_hashid($post['salt'], $post['ip_str'], $dst_cfg['hashid_salt']);
      }

      // set nameblock country code if flags enabled OR country code is T1/VPN
      $country_nb = null;
      if ($dst_cfg['flags'] == true || $post['country'] === 't1' || $post['country'] === 'vpn') {
        $country_nb = $post['country'];
      }

      // re-render nameblock
      $name = funcs_board_default_name($dst_cfg, $post['name'], $post['tripcode']);
      $nameblock = funcs_board_render_nameblock($name, $post['tripcode'], $post['email'], $hashid, $country_nb, $post['role'], $post['timestamp']);

      // re-render file
      $file_rendered = $post['file'];
      if ($post['embed'] === 1) {
        $file_rendered = rawurlencode($file_rendered);
      }

      $new_post = [
        'post_id'             => $new_post_id,
        'board_id'            => $dst_board_id,
        'parent_id'           => $new_parent_id,
        'salt'                => $post['salt'],
        'req_role'            => $dst_cfg['req_role'],
        'role'                => $post['role'],
        'name'                => $post['name'],
        'tripcode'            => $post['tripcode'],
        'nameblock'           => $nameblock,
        'email'               => $post['email'],
        'subject'             => $post['subject'],
        'message'             => $post['message'],
        'message_rendered'    => $message['rendered'],
        'message_truncated'   => $message['truncated'],
        'password'            => $post['password'],
        'file'                => $post['file'],
        'file_rendered'       => $file_rendered,
        'file_hex'            => $post['file_hex'],
        'file_original'       => $post['file_original'],
        'file_size'           => $post['file_size'],
        'file_size_formatted' => $post['file_size_formatted'],
        'file_mime'           => $post['file_mime'],
        'file_meta'           => $post['file_meta'],
        'image_width'         => $post['image_width'],
        'image_height'        => $post['image_height'],
        'thumb'               => $post['thumb'],
        'thumb_width'         => $post['thumb_width'],
        'thumb_height'        => $post['thumb_height'],
        'audio_album'         => $post['audio_album'],
        'embed'               => $post['embed'],
        'timestamp'           => $post['timestamp'],
        'bumped'              => $post['bumped'],
        'ip'                  => $post['ip_str'],
        'country'             => $post['country'],
      ];

      if (insert_post($new_post) === false) {
        throw new \AppException('funcs_manage', 'move_thread', "failed to insert post {$new_post_id} on /{$dst_board_id}/", SC_INTERNAL_ERROR);
      }
    }

    // re-map hides
    $hides_moved = [];
    foreach ($hides as $hide) {
      $new_post_id = $id_map[intval($hide['post_id'])] ?? null;
      if ($new_post_id === null) {
        continue;
      }

      $hides_moved[] = [
        'session_id' => $hide['session_id'],
        'board_id'   => $dst_board_id,
        'post_id'    => $new_post_id,
        'timestamp'  => intval($hide['timestamp'])
      ];
    }
    insert_hides($hides_moved);

    // preserve sticky/locked state on the new OP
    if ($posts[0]['stickied'] === 1) {
      toggle_post_stickied($dst_board_id, $new_op_id);
    }
    if ($posts[0]['locked'] === 1) {
      toggle_post_locked($dst_board_id, $new_op_id);
    }

    // append system message
    funcs_manage_create_system_post($dst_board_id, $new_op_id, "Thread moved from >>>/{$src_board_id}/");

    $dbh->commit();
  } catch (\Exception $e) {
    $dbh->rollBack();
    throw $e;
  }

  // record post history for redirect
  insert_post_history($src_board_id, $thread_id, null, PostEvent::Moved->value, $dst_board_id, $new_op_id);

  // refresh auto increment tables
  refresh_post_auto_increment($src_board_id);
  refresh_post_auto_increment($dst_board_id);

  $post_count = count($posts);
  $status = "Moved thread /{$src_board_id}/{$thread_id}/ ({$post_count} posts) to /{$dst_board_id}/{$new_op_id}/";
  funcs_manage_log($status);
  return $status;
}

/**
 * Rewrites post references in a raw message for thread move.
 */
function funcs_manage_rewrite_message_references(string $message, string $src_board_id, array $id_map): string {
  $message = preg_replace_callback('/>>>\/(' . preg_quote($src_board_id, '/') . ')\/([0-9]{1,16})/', function ($m) use ($id_map) {
    $old_id = intval($m[2]);
    if (isset($id_map[$old_id])) {
      return '>>' . $id_map[$old_id];
    }
    return $m[0];
  }, $message);

  $message = preg_replace_callback('/>>([0-9]{1,16})/', function ($m) use ($src_board_id, $id_map) {
    $old_id = intval($m[1]);
    if (isset($id_map[$old_id])) {
      return '>>' . $id_map[$old_id];
    }
    return '>>>/' . $src_board_id . '/' . $old_id;
  }, $message);

  return $message;
}

/**
 * Creates and inserts a system post as a reply to a thread.
 */
function funcs_manage_create_system_post(string $board_id, int $parent_id, string $message): int {
  $board_cfg = funcs_common_get_board_cfg($board_id);
  $parent = select_post($board_id, $parent_id);
  if (!$parent) {
    throw new \AppException('funcs_manage', 'create_system_post', "thread /{$board_id}/{$parent_id}/ not found", SC_NOT_FOUND);
  }

  $post_id = generate_post_auto_increment($board_id);
  $timestamp = time();
  $name = funcs_board_default_name($board_cfg, null);
  $subject = funcs_board_default_subject($board_cfg, null);
  $nameblock = funcs_board_render_nameblock($name, null, null, null, null, MB_ROLE_SYSTEM, $timestamp);
  $message_rendered = funcs_board_render_message($board_id, $parent_id, $message, $board_cfg['truncate']);

  $post = [
    'post_id'             => $post_id,
    'board_id'            => $board_id,
    'parent_id'           => $parent_id,
    'salt'                => $parent['salt'],
    'req_role'            => $board_cfg['req_role'],
    'role'                => MB_ROLE_SYSTEM,
    'name'                => $name,
    'tripcode'            => null,
    'nameblock'           => $nameblock,
    'email'               => null,
    'subject'             => $subject !== '' ? funcs_common_clean_field($subject) : null,
    'message'             => $message,
    'message_rendered'    => $message_rendered['rendered'],
    'message_truncated'   => $message_rendered['truncated'],
    'password'            => null,
    'file'                => null,
    'file_rendered'       => null,
    'file_hex'            => null,
    'file_original'       => null,
    'file_size'           => null,
    'file_size_formatted' => null,
    'file_mime'           => null,
    'file_meta'           => null,
    'image_width'         => null,
    'image_height'        => null,
    'thumb'               => null,
    'thumb_width'         => null,
    'thumb_height'        => null,
    'audio_album'         => null,
    'embed'               => 0,
    'timestamp'           => $timestamp,
    'bumped'              => $timestamp,
    'ip'                  => '127.0.0.1',
    'country'             => null,
  ];

  $result = insert_post($post);
  if ($result === false) {
    throw new \AppException('funcs_manage', 'create_system_post', "failed to insert system post on /{$board_id}/", SC_INTERNAL_ERROR);
  }

  return $post_id;
}

/**
 * Bans the files of the selected posts in the file scanner by their hashes and deletes the posts.
 * Other posts with the same file keep their text but the file is removed from them.
 *
 * With $keep_failed set, posts whose files fail to be banned are kept so the ban can be retried,
 * otherwise they are deleted anyway.
 */
function funcs_manage_file_scanner_ban(FileScannerClient $client, array $select, BannedContentType $content_type, ?string $comment, bool $keep_failed): string {
  $selected = [];
  $banned = 0;
  $failed = [];
  $delete = [];
  $file_hexes = [];
  foreach ($select as $val) {
    // parse board id and post id
    $selected_parsed = explode('/', $val);
    $selected_board_id = $selected_parsed[0];
    $selected_post_id = intval($selected_parsed[1]);
    $selected[] = "{$selected_board_id}/{$selected_post_id}";

    // select target post and the stored files of its upload, posts without an uploaded file are only deleted
    $target_post = select_post($selected_board_id, $selected_post_id);
    $paths = $target_post ? funcs_common_get_file_scanner_paths($target_post) : [];
    if (empty($paths)) {
      $delete[] = "{$selected_board_id}/{$selected_post_id}";
      continue;
    }

    // ban the stored files, a tegaki replay also has a drawing
    try {
      foreach ($paths as $path) {
        $client->ban($path, $content_type, $comment);
      }
      $banned++;
    } catch (FileScannerException $e) {
      error_log('file-scanner: ban failed: ' . $e->getMessage());
      $failed[] = "/{$selected_board_id}/{$selected_post_id}/";
      if ($keep_failed) {
        continue;
      }
    }

    $delete[] = "{$selected_board_id}/{$selected_post_id}";
    $file_hexes[] = $target_post['file_hex'];
  }

  $status = "Banned files of {$banned} posts by hash as {$content_type->value}";
  if (!empty($failed)) {
    $status .= '<br>WARNING: failed to ban the files of ' . count($failed) . ' posts (' . implode(', ', $failed) . '), see the error log - ';
    $status .= $keep_failed
      ? 'the posts were kept so the ban can be retried'
      : 'the posts are deleted anyway, but re-uploads of their files are not blocked';
  }

  // remove the files from the other posts with the same files (identical uploads share one stored file)
  $others = [];
  foreach (array_unique($file_hexes) as $file_hex) {
    foreach (select_posts_by_file_hex($file_hex) as $other) {
      $other_key = "{$other['board_id']}/{$other['post_id']}";
      if (!in_array($other_key, $selected, true)) {
        $others[$other_key] = $other;
      }
    }
  }
  if (!empty($others)) {
    $warnings = [];
    foreach ($others as $other) {
      $warnings = array_merge($warnings, funcs_common_delete_post_files($other));
      if (!clear_post_files($other['board_id'], $other['post_id'])) {
        $warnings[] = "Failed to clear file columns of post /{$other['board_id']}/{$other['post_id']}/";
      }
    }

    $status .= '<br>Removed the file from ' . count($others) . ' other posts with the same file (' . implode(', ', array_map(fn($key) => "/{$key}/", array_keys($others))) . ')';
    if (count($warnings) > 0) {
      $status .= '<br>Warnings:<br>- ' . implode('<br>- ', $warnings);
    }
  }
  funcs_manage_log($status);

  // delete the posts
  if (!empty($delete)) {
    $status .= '<br>' . funcs_manage_delete($delete);
  }

  return $status;
}

/**
 * Validates an optional file scanner hash comment, returns an error message or null if valid.
 */
function funcs_manage_validate_file_scanner_comment(string $comment): ?string {
  if (mb_strlen($comment) > 256) {
    return 'Comment exceeds maximum length of 256 characters';
  }

  return null;
}

/**
 * Bans a file in the file scanner by its hex encoded SHA256 and optionally its PDQ hash, the same way the
 * file-scanner microservice bans an uploaded file. Hashes that are already banned are skipped.
 */
function funcs_manage_create_file_scanner_hash(string $sha256, string $pdq, int $quality, BannedMediaType $type, BannedContentType $content_type, string $comment, string $originator): string {
  $sha256 = strtolower(trim($sha256));
  if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
    return 'Invalid SHA256 hash, expected 64 hex characters';
  }

  $pdq = strtolower(trim($pdq));
  if ($pdq !== '' && preg_match('/\A[0-9a-f]{64}\z/', $pdq) !== 1) {
    return 'Invalid PDQ hash, expected 64 hex characters';
  }

  // optional free text, stored as is and escaped when rendered (same as the file-scanner microservice)
  $comment = trim($comment);
  $comment_error = funcs_manage_validate_file_scanner_comment($comment);
  if ($comment_error !== null) {
    return $comment_error;
  }

  $originator = trim($originator);
  if ($originator === '') {
    $originator = 'manual';
  }
  if (mb_strlen($originator) > 32) {
    return 'Originator exceeds maximum length of 32 characters';
  }

  // every file is banned by its SHA256, optionally also by its PDQ hash
  $hashes = [['sha256', $sha256, 100]];
  if ($pdq !== '') {
    $hashes[] = ['pdq', $pdq, $quality];
  }

  $inserted = 0;
  foreach ($hashes as [$algorithm, $hash, $hash_quality]) {
    $inserted += insert_file_scanner_hash([
      'sha256' => $sha256,
      'type' => $type->value,
      'content_type' => $content_type->value,
      'comment' => $comment !== '' ? $comment : null,
      'algorithm' => $algorithm,
      'hash' => $hash,
      'quality' => $hash_quality,
      'originator' => $originator,
    ]);
  }

  $status = "Created {$inserted} file hashes as {$content_type->value}";
  if ($inserted < count($hashes)) {
    $status .= ' (' . (count($hashes) - $inserted) . ' already existed)';
  }
  funcs_manage_log($status);
  return $status;
}

/**
 * Returns the ids of the hash rows to act on, the given row or with $all every hash row of the same file.
 */
function funcs_manage_get_file_scanner_hash_ids(array $row, bool $all): array {
  if (!$all) {
    return [$row['id']];
  }

  return array_column(select_file_scanner_hashes_by_sha256(bin2hex($row['sha256'])), 'id');
}

function funcs_manage_edit_file_scanner_hash(int $id, BannedContentType $content_type, string $comment, bool $all = false): string {
  // get the existing hash
  $row = select_file_scanner_hash_by_id($id);
  if (!$row) {
    return "File hash #{$id} not found";
  }

  $comment = trim($comment);
  $comment_error = funcs_manage_validate_file_scanner_comment($comment);
  if ($comment_error !== null) {
    return $comment_error;
  }

  // update the hash (or every hash of the same file)
  $ids = funcs_manage_get_file_scanner_hash_ids($row, $all);
  update_file_scanner_hashes($ids, $content_type->value, $comment !== '' ? $comment : null);

  $status = count($ids) > 1
    ? 'Updated ' . count($ids) . ' file hashes (#' . implode(', #', $ids) . ')'
    : "Updated file hash #{$id}";
  funcs_manage_log($status);
  return $status;
}

function funcs_manage_delete_file_scanner_hash(int $id, bool $all = false): string {
  // get the existing hash
  $row = select_file_scanner_hash_by_id($id);
  if (!$row) {
    return "File hash #{$id} not found";
  }

  // delete the hash (or every hash of the same file)
  $ids = funcs_manage_get_file_scanner_hash_ids($row, $all);
  delete_file_scanner_hashes($ids);

  $status = count($ids) > 1
    ? 'Deleted ' . count($ids) . ' file hashes (#' . implode(', #', $ids) . ')'
    : "Deleted file hash #{$id}";
  funcs_manage_log($status);
  return $status;
}

/**
 * Validates the input of a post filter form, returns the filter row to store or an error message.
 * Fields that are not used by the filter action are stored as NULL.
 *
 * @param array $input board_id (string, empty = all boards), match_type (PostFilterMatchType), pattern (string),
 *   action (PostFilterAction), replacement (string), duration (?int seconds), reason (string), comment (string),
 *   enabled (bool)
 */
function funcs_manage_validate_post_filter(array $input): array|string {
  // board scope, posts are never created on boards of type 'main'
  $board_id = trim($input['board_id']);
  $boards = funcs_common_get_boards();
  if ($board_id !== '' && (!isset($boards[$board_id]) || $boards[$board_id]['type'] === 'main')) {
    return 'Invalid board';
  }

  // the pattern and replacement are stored as is (whitespace may be significant) and escaped when rendered
  $pattern_error = PostFilter::validate($input['match_type'], $input['pattern']);
  if ($pattern_error !== null) {
    return $pattern_error;
  }

  $action = $input['action'];

  if (mb_strlen($input['replacement']) > 256) {
    return 'Replacement exceeds maximum length of 256 characters';
  }

  if ($action === PostFilterAction::Ban && $input['duration'] === null) {
    return 'Duration is required for the ban action';
  }

  // the reason is shown to the poster, a ban stores it HTML escaped in the bans table so the escaped length is checked
  $reason = trim($input['reason']);
  if ($action === PostFilterAction::Ban && $reason === '') {
    return 'Reason is required for the ban action';
  }
  if (mb_strlen(funcs_common_clean_field($reason)) > 256) {
    return 'Reason exceeds maximum length of 256 characters (HTML special characters count as several characters)';
  }

  $comment = trim($input['comment']);
  if (mb_strlen($comment) > 256) {
    return 'Comment exceeds maximum length of 256 characters';
  }

  return [
    'board_id'    => $board_id !== '' ? $board_id : null,
    'match_type'  => $input['match_type']->value,
    'pattern'     => $input['pattern'],
    'action'      => $action->value,
    'replacement' => $action === PostFilterAction::Replace ? $input['replacement'] : null,
    'duration'    => $action === PostFilterAction::Ban ? $input['duration'] : null,
    'reason'      => $action !== PostFilterAction::Replace && $reason !== '' ? $reason : null,
    'comment'     => $comment !== '' ? $comment : null,
    'enabled'     => $input['enabled'] ? 1 : 0,
  ];
}

/**
 * Returns a short description of a post filter for status messages, without the pattern.
 * NOTE: not for logs, logs are public (/logs) and must not disclose the filters.
 */
function funcs_manage_describe_post_filter(array $filter): string {
  $board = $filter['board_id'] !== null ? "/{$filter['board_id']}/" : 'all boards';
  $enabled = $filter['enabled'] ? '' : ', disabled';
  return "({$filter['match_type']}, {$filter['action']}, {$board}{$enabled})";
}

function funcs_manage_create_post_filter(array $input): string {
  $filter = funcs_manage_validate_post_filter($input);
  if (is_string($filter)) {
    return $filter;
  }

  $id = insert_post_filter($filter);

  // log without the filter details, logs are public
  funcs_manage_log("Created filter #{$id}");
  return "Created filter #{$id} " . funcs_manage_describe_post_filter($filter);
}

function funcs_manage_edit_post_filter(int $id, array $input): string {
  // get the existing filter
  if (!select_post_filter_by_id($id)) {
    return "Filter #{$id} not found";
  }

  $filter = funcs_manage_validate_post_filter($input);
  if (is_string($filter)) {
    return $filter;
  }

  // update the filter (timestamp is kept as the creation time)
  $filter['id'] = $id;
  update_post_filter($filter);

  // log without the filter details, logs are public
  funcs_manage_log("Updated filter #{$id}");
  return "Updated filter #{$id} " . funcs_manage_describe_post_filter($filter);
}

function funcs_manage_delete_post_filter(int $id): string {
  // get the existing filter
  if (!select_post_filter_by_id($id)) {
    return "Filter #{$id} not found";
  }

  delete_post_filter($id);

  $status = "Deleted filter #{$id}";
  funcs_manage_log($status);
  return $status;
}

/**
 * Returns a printable name of a config board ID.
 */
function funcs_manage_config_where(string $board_id): string {
  return $board_id === ConfigSchema::GLOBAL ? 'global' : "/{$board_id}/";
}

/**
 * Parses a value of the manage config form, see configform.phtml.
 *
 * @param array $input value (string), null (set if the value is null)
 * @return array{0: mixed, 1: ?string} the value and an error message (null if the value could be parsed)
 */
function funcs_manage_parse_config_value(ConfigKey $definition, array $input): array {
  if ($definition->nullable && isset($input['null'])) {
    return [null, null];
  }

  $raw = $input['value'] ?? null;
  if (!is_string($raw)) {
    return [null, 'value is missing'];
  }

  switch ($definition->type) {
    case ConfigType::Bool:
      return match ($raw) {
        '1' => [true, null],
        '0' => [false, null],
        default => [null, 'expected true or false'],
      };
    case ConfigType::Int:
      $int = filter_var(trim($raw), FILTER_VALIDATE_INT);
      return $int === false ? [null, 'expected an integer'] : [$int, null];
    case ConfigType::Float:
      return is_numeric(trim($raw)) ? [(float) trim($raw), null] : [null, 'expected a number'];
    case ConfigType::String:
      return [str_replace("\r\n", "\n", $raw), null];
    case ConfigType::Json:
      try {
        $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
      } catch (\JsonException $e) {
        return [null, "invalid JSON: {$e->getMessage()}"];
      }
      return is_array($json) ? [$json, null] : [null, 'expected a JSON array or object'];
  }
}

/**
 * Sets a config value of a board ('global' = site-wide).
 *
 * @param array $input see funcs_manage_parse_config_value()
 */
function funcs_manage_config_set(string $board_id, string $key, array $input): string {
  $definition = ConfigSchema::get($key);
  if ($definition === null) {
    return 'Unknown config key';
  }

  $where = funcs_manage_config_where($board_id);
  if ($board_id !== ConfigSchema::GLOBAL && !in_array($board_id, ConfigStore::instance()->board_ids(), true)) {
    return "Board {$where} not found";
  }

  // secrets are never sent to the browser, their field is always empty: an empty secret keeps the current value and a
  // typed secret wins over the null checkbox
  if ($definition->secret) {
    if (($input['value'] ?? '') !== '') {
      unset($input['null']);
    } else if (!isset($input['null'])) {
      return "Kept {$key} of {$where}";
    }
  }

  [$value, $error] = funcs_manage_parse_config_value($definition, $input);
  if ($error !== null) {
    return "Invalid value of {$key}: {$error}";
  }

  try {
    (new ConfigRepository(get_db_handle()))->upsert($board_id, $key, $value);
  } catch (\InvalidArgumentException $e) {
    return "Invalid value: {$e->getMessage()}";
  }

  // log the key only, logs are public
  funcs_manage_log("Updated config {$key} of {$where}");
  return "Updated {$key} of {$where}";
}

/**
 * Deletes a config value of a board ('global' = site-wide), the board inherits the site-wide value again and a
 * site-wide value falls back to its default.
 */
function funcs_manage_config_reset(string $board_id, string $key): string {
  $definition = ConfigSchema::get($key);
  if ($definition === null) {
    return 'Unknown config key';
  }

  if ($definition->scope === ConfigScope::Board) {
    return "{$key} is required on every board, it cannot be reset";
  }

  $where = funcs_manage_config_where($board_id);
  if (!(new ConfigRepository(get_db_handle()))->delete($board_id, $key)) {
    return "{$key} of {$where} is not set";
  }

  funcs_manage_log("Reset config {$key} of {$where}");
  return $board_id === ConfigSchema::GLOBAL ? "Reset {$key} to its default" : "Reset {$key} of {$where}, it inherits the global value";
}

/**
 * Creates a board, optionally with the settings (the rows, not the inherited values) of another board.
 *
 * @param array $input board_id, name, desc, type, position, copy_from (board ID, empty = none)
 */
function funcs_manage_config_create_board(array $input): string {
  $store = ConfigStore::instance();

  $board_id = trim($input['board_id'] ?? '');
  if (($error = ConfigSchema::validate_board_id($board_id)) !== null) {
    return ucfirst($error);
  }

  if (in_array($board_id, $store->board_ids(), true)) {
    return "Board /{$board_id}/ already exists";
  }

  $position = filter_var(trim($input['position'] ?? ''), FILTER_VALIDATE_INT);
  if ($position === false) {
    return 'Invalid position, expected an integer';
  }

  $values = [];
  $copy_from = trim($input['copy_from'] ?? '');
  if ($copy_from !== '') {
    if (!in_array($copy_from, $store->board_ids(), true)) {
      return "Board /{$copy_from}/ not found";
    }

    foreach ($store->values()[$copy_from] as $key => $value) {
      if (ConfigSchema::get($key)->scope === ConfigScope::Inheritable) {
        $values[$key] = $value;
      }
    }
  }

  $values = [
    'name' => trim($input['name'] ?? ''),
    'desc' => trim($input['desc'] ?? ''),
    'type' => trim($input['type'] ?? ''),
    'position' => $position,
  ] + $values;

  foreach ($values as $key => $value) {
    if (($error = ConfigSchema::validate_write($board_id, $key, $value)) !== null) {
      return "Invalid value: {$error}";
    }
  }

  $dbh = get_db_handle();
  $repository = new ConfigRepository($dbh);
  $dbh->beginTransaction();
  try {
    foreach ($values as $key => $value) {
      $repository->upsert($board_id, $key, $value);
    }
    $dbh->commit();
  } catch (\Exception $e) {
    $dbh->rollBack();
    throw $e;
  }

  $status = "Created board /{$board_id}/" . ($copy_from !== '' ? " with the settings of /{$copy_from}/" : '');
  funcs_manage_log($status);
  return $status;
}

/**
 * Deletes a board without posts.
 */
function funcs_manage_config_delete_board(string $board_id): string {
  $store = ConfigStore::instance();
  if (!in_array($board_id, $store->board_ids(), true)) {
    return "Board /{$board_id}/ not found";
  }

  // NOTE: an empty config table takes the whole site down, including /manage/
  if ($store->board($board_id) !== null && count($store->boards()) <= 1) {
    return 'The last board cannot be deleted';
  }

  $posts_n = count_board_posts($board_id);
  if ($posts_n > 0) {
    return "Board /{$board_id}/ has {$posts_n} posts, only a board without posts can be deleted";
  }

  (new ConfigRepository(get_db_handle()))->delete_board($board_id);

  $status = "Deleted board /{$board_id}/";
  funcs_manage_log($status);
  return $status;
}

/**
 * Returns the config access (the roles required to view and edit config keys), loaded once per request.
 */
function funcs_manage_config_access(): ConfigAccess {
  static $access = null;

  if ($access === null) {
    $access = ConfigAccess::load(get_db_handle());
    foreach ($access->errors() as $error) {
      error_log("config: {$error}");
    }
  }

  return $access;
}

/**
 * Returns true if the logged in account can view and edit a config key on a board ('global' = site-wide).
 */
function funcs_manage_config_can_edit(string $board_id, string $key): bool {
  return funcs_manage_config_access()->can_edit(funcs_common_get_role(), $board_id, $key, ConfigStore::instance());
}

/**
 * Sets the role required to view and edit a config key, on every board.
 */
function funcs_manage_config_set_access(string $key, int $req_role): string {
  try {
    (new ConfigAccessRepository(get_db_handle()))->set($key, $req_role);
  } catch (\InvalidArgumentException $e) {
    return 'Invalid access: ' . $e->getMessage();
  }

  $role = match ($req_role) {
    MB_ROLE_ADMIN => 'admin',
    MB_ROLE_MODERATOR => 'moderator',
    default => 'superadmin',
  };

  funcs_manage_log("Set access of config {$key} to {$role}");
  return "Set access of {$key} to {$role}";
}
