<?php

namespace minichan\modules;

use Closure;
use minichan\core;

require_once __ROOT__ . '/core/module.php';
require_once __ROOT__ . '/core/renderer.php';
require_once __ROOT__ . '/core/binary_form.php';
require_once __ROOT__ . '/core/integrations/file_scanner.php';
require_once __ROOT__ . '/core/post_filter.php';
require_once __ROOT__ . '/common/config.php';
require_once __ROOT__ . '/common/exception.php';
require_once __ROOT__ . '/common/database.php';
require_once __ROOT__ . '/common/funcs_common.php';
require_once __ROOT__ . '/models/post_history.php';
require_once __DIR__ . '/funcs_board.php';

use minichan\core\integrations;
use minichan\models\PostEvent;

class BoardModule implements core\Module
{
	private core\HtmlRenderer $renderer;
	private integrations\FileScannerClient $file_scanner;
	private ?core\App $app = null;

	public function __construct()
	{
		$this->renderer = new core\HtmlRenderer();
		$this->file_scanner = new integrations\FileScannerClient('http://' . FILE_SCANNER_HOST . ':8000');
	}

	public function __destruct() {}

	public function init(core\App &$app): void
	{
		$this->app = $app;
		$this->renderer->set_var('app', $app);
	}

	public function register_middleware(core\Router &$router): void
	{
		$router->add_middleware(function () {
			$s_age = time() - $_SESSION['created'];
			$s_age_min = cfg('session_age_min');
			if ($s_age < $s_age_min && in_array($_SERVER['REQUEST_METHOD'], [HTTP_POST, HTTP_PUT, HTTP_PATCH, HTTP_DELETE]))
			{
				$s_timeout = $s_age_min - $s_age;
				header('Content-Type:application/json');
				http_response_code(SC_FORBIDDEN);
				echo json_encode(['error_message' => "please wait {$s_timeout} seconds"]);
				return false;
			}
		});
	}

	public function register_routes(core\Router &$router): void
	{
		$router->add_route(HTTP_GET, '/:board_id', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);
			$board_query_id = $board_cfg['type'] !== 'main' ? $board_cfg['id'] : null;
			$board_threads_per_page = $board_cfg['threads_per_page'];
			$board_posts_per_preview = $board_cfg['posts_per_preview'];

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// get board filters for main-type boards
			$board_filters = $board_cfg['type'] === 'main' ? select_board_filters($session_id) : [];

			// get query params
			$query_params = funcs_common_parse_query_str($_SERVER);
			$query_page = funcs_common_parse_input_int($query_params, 'page', 0, 0, 1000);

			// get threads
			$threads = select_threads($session_id, $user_role, $board_query_id, true, $board_threads_per_page * $query_page, $board_threads_per_page, false);

			// get replies
			foreach ($threads as $key => $thread) {
				$threads[$key]['replies'] = select_replies_preview($session_id, $thread['board_id'], $thread['post_id'], 0, $board_posts_per_preview);
				$threads[$key]['replies_n'] = count_posts('NULL', $thread['board_id'], $thread['post_id'], false);
			}

			// get thread count
			$threads_n = count_threads($session_id, $board_query_id, false);

			echo $this->renderer->render(__DIR__ . '/templates/board.phtml', [
				'board' => $board_cfg,
				'threads' => $threads,
				'page' => $query_page,
				'page_n' => ceil($threads_n / $board_threads_per_page),
				'board_filters' => $board_filters
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/catalog', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);
			$board_query_id = $board_cfg['type'] !== 'main' ? $board_cfg['id'] : null;
			$board_threads_per_catalog_page = $board_cfg['threads_per_catalog_page'];

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// get board filters for main-type boards
			$board_filters = $board_cfg['type'] === 'main' ? select_board_filters($session_id) : [];

			// get query params
			$query_params = funcs_common_parse_query_str($_SERVER);
			$query_page = funcs_common_parse_input_int($query_params, 'page', 0, 0, 1000);
			$query_sort = funcs_board_catalog_sort_key($query_params['sort'] ?? null);
			$sort = funcs_board_catalog_sorts()[$query_sort];

			// get threads, with their reply counts
			$threads = select_catalog_threads($session_id, $user_role, $board_query_id, $sort['order_by'], $sort['stickied_first'], $board_threads_per_catalog_page * $query_page, $board_threads_per_catalog_page);

			// get thread count
			$threads_n = count_threads($session_id, $board_query_id, false);

			echo $this->renderer->render(__DIR__ . '/templates/catalog.phtml', [
				'board' => $board_cfg,
				'threads' => $threads,
				'page' => $query_page,
				'page_n' => ceil($threads_n / $board_threads_per_catalog_page),
				'board_filters' => $board_filters,
				'sort' => $query_sort,
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/hidden', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);
			$board_query_id = $board_cfg['type'] !== 'main' ? $board_cfg['id'] : null;
			$board_threads_per_page = $board_cfg['threads_per_page'];

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// get board filters for main-type boards
			$board_filters = $board_cfg['type'] === 'main' ? select_board_filters($session_id) : [];

			// get query params
			$query_params = funcs_common_parse_query_str($_SERVER);
			$query_page = funcs_common_parse_input_int($query_params, 'page', 0, 0, 1000);

			// get threads
			$threads = select_threads($session_id, $user_role, $board_query_id, true, $board_threads_per_page * $query_page, $board_threads_per_page, true);

			// do not show replies for hidden threads
			foreach ($threads as $key => $thread) {
				$threads[$key]['replies'] = [];
				$threads[$key]['replies_n'] = count_posts('NULL', $thread['board_id'], $thread['post_id'], false);
			}

			// get thread count
			$threads_n = count_threads($session_id, $board_query_id, true);

			echo $this->renderer->render(__DIR__ . '/templates/hidden.phtml', [
				'board' => $board_cfg,
				'threads' => $threads,
				'page' => $query_page,
				'page_n' => ceil($threads_n / $board_threads_per_page),
				'board_filters' => $board_filters
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/rss', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);
			$board_query_id = $board_cfg['type'] !== 'main' ? $board_cfg['id'] : null;

			// RSS feeds are public only
			if ($board_cfg['req_role'] !== null) {
				throw new \AppException('board', 'rss', 'access denied', SC_UNAUTHORIZED);
			}

			// get recent threads (no session-based filtering for RSS)
			$threads = select_threads('', null, $board_query_id, true, 0, 20, false);

			// build base URL
			$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
			$base_url = $scheme . '://' . $_SERVER['HTTP_HOST'];
			$board_url = $base_url . '/' . $board_cfg['id'] . '/';

			// build RSS 2.0 XML
			$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
			$xml .= '<rss version="2.0">' . "\n";
			$xml .= '<channel>' . "\n";
			$xml .= '<title>' . htmlspecialchars('/' . $board_cfg['id'] . '/ - ' . $board_cfg['name'], ENT_XML1, 'UTF-8') . '</title>' . "\n";
			$xml .= '<link>' . htmlspecialchars($board_url, ENT_XML1, 'UTF-8') . '</link>' . "\n";
			$xml .= '<description>' . htmlspecialchars($board_cfg['desc'], ENT_XML1, 'UTF-8') . '</description>' . "\n";

			if (!empty($threads)) {
				$xml .= '<lastBuildDate>' . date(DATE_RSS, $threads[0]['bumped']) . '</lastBuildDate>' . "\n";
			}

			foreach ($threads as $thread) {
				$thread_url = $base_url . '/' . $thread['board_id'] . '/' . $thread['post_id'] . '/';
				$title = !empty($thread['subject']) ? $thread['subject'] : 'No.' . $thread['post_id'];

				$xml .= '<item>' . "\n";
				$xml .= '<title>' . htmlspecialchars($title, ENT_XML1, 'UTF-8') . '</title>' . "\n";
				$xml .= '<link>' . htmlspecialchars($thread_url, ENT_XML1, 'UTF-8') . '</link>' . "\n";
				$xml .= '<description><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $thread['message_rendered']) . ']]></description>' . "\n";
				$xml .= '<pubDate>' . date(DATE_RSS, $thread['timestamp']) . '</pubDate>' . "\n";
				$xml .= '<guid>' . htmlspecialchars($thread_url, ENT_XML1, 'UTF-8') . '</guid>' . "\n";
				$xml .= '</item>' . "\n";
			}

			$xml .= '</channel>' . "\n";
			$xml .= '</rss>';

			header('Content-Type: application/rss+xml; charset=UTF-8');
			echo $xml;
		});

		$router->add_route(HTTP_GET, '/:board_id/info', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			echo $this->renderer->render(__DIR__ . '/templates/components/board_info.phtml', [
				'board' => $board_cfg
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/:thread_id', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// get thread
			$thread = select_post($board_cfg['id'], $vars['thread_id']);
			if ($thread == null) {
				// check post history for redirects or specific 404 messages
				$history = select_post_history($board_cfg['id'], $vars['thread_id']);
				if ($history) {
					$event = PostEvent::from($history['event']);
					if ($event === PostEvent::Moved) {
						header("Location: /{$history['dst_board_id']}/{$history['dst_post_id']}/", true, 301);
						return;
					}
					$msg = match ($event) {
						PostEvent::DeletedAdmin => "thread /{$board_cfg['id']}/{$vars['thread_id']}/ was deleted by a moderator",
						PostEvent::DeletedUser => "thread /{$board_cfg['id']}/{$vars['thread_id']}/ was deleted by its author",
						PostEvent::Expired => "thread /{$board_cfg['id']}/{$vars['thread_id']}/ was deleted because it expired",
					};
					throw new \AppException('index', 'route', $msg, SC_NOT_FOUND);
				}
				throw new \AppException('index', 'route', "thread with ID /{$board_cfg['id']}/{$vars['thread_id']} not found", SC_NOT_FOUND);
			} else if ($thread['parent_id'] != null) {
				throw new \AppException('index', 'route', 'not a valid thread', SC_NOT_FOUND);
			}

			// check if thread is pinned
			$thread['pinned'] = select_pin($session_id, $board_cfg['id'], $thread['post_id']) != null;

			// get replies
			$thread['replies'] = select_posts($session_id, $user_role, $thread['board_id'], $thread['post_id'], false, 0, 9001);
			$thread['replies_n'] = count($thread['replies']);

			echo $this->renderer->render(__DIR__ . '/templates/thread.phtml', [
				'board' => $board_cfg,
				'thread' => $thread
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/:thread_id/replies', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// get query params
			$query_params = funcs_common_parse_query_str($_SERVER);
			$query_post_id_after = funcs_common_parse_input_int($query_params, 'post_id_after', 0, 0, null);

			// get thread
			$thread = select_post($board_cfg['id'], $vars['thread_id']);
			if ($thread == null) {
				throw new \AppException('index', 'route', "thread with ID /{$board_cfg['id']}/{$vars['thread_id']} not found", SC_NOT_FOUND);
			} else if ($thread['parent_id'] != null) {
				throw new \AppException('index', 'route', 'not a valid thread', SC_NOT_FOUND);
			}

			// get replies
			$posts = select_replies_after($session_id, $user_role, $thread['board_id'], $thread['post_id'], $query_post_id_after, false, 0, 9001);
			$reply_offset = count_posts('NULL', $board_cfg['id'], $thread['post_id'], false) - count($posts);

			echo $this->renderer->render(__DIR__ . '/templates/replies.phtml', [
				'board' => $board_cfg,
				'posts' => $posts,
				'reply_offset' => $reply_offset
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/:post_id/report', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			$user_role = funcs_common_get_role();
			if (!funcs_board_check_access($board_cfg, $user_role)) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			// get post
			$post = select_post($board_cfg['id'], $vars['post_id']);
			if ($post == null) {
				throw new \AppException('index', 'route', "post with ID /{$board_cfg['id']}/{$vars['post_id']} not found", SC_NOT_FOUND);
			}

			echo $this->renderer->render(__DIR__ . '/templates/report.phtml', [
				'board' => $board_cfg,
				'post' => $post
			]);
		});

		$router->add_route(HTTP_GET, '/:board_id/:post_id/download', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			// get post
			$post = select_post($board_cfg['id'], $vars['post_id']);
			if ($post == null) {
				throw new \AppException('index', 'route', "post with ID /{$board_cfg['id']}/{$vars['post_id']} not found", SC_NOT_FOUND);
			}

			// check file exists
			$file_path = __PUBLIC__ . $post['file'];
			if (!file_exists($file_path)) {
				throw new \AppException('index', 'route', "file with ID /{$board_cfg['id']}/{$vars['post_id']} not found", SC_NOT_FOUND);
			}

			header('Content-Type:' . mime_content_type($file_path));
			$safe_filename = str_replace(['"', "\r", "\n", "\0"], '', $post['file_original']);
			header('Content-Disposition: attachment; filename="' . $safe_filename . '"');
			readfile($file_path);
		});

		$router->add_route(HTTP_POST, '/:board_id', function ($vars) {
			$error_code = null;
			$error_message = null;
			
			try {
				$result = $this->handle_postform($vars, 'board');
				foreach ($result['headers'] as $key => $val) {
					header("{$key}:{$val}");
				}
				http_response_code($result['status']);
				echo $result['body'];
				return;
			} catch (\AppException $ex) {
				$error_code = $ex->getCode();
				$error_message = $ex->getMessage();
			} catch (\DbException $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			} catch (\Exception $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			}
			
			header('Content-Type:application/json');
			http_response_code($error_code);
			echo json_encode(['error_message' => $error_message]);
		});

		$router->add_route(HTTP_POST, '/:board_id/delete', function ($vars) {
			$error_code = null;
			$error_message = null;
			
			try {
				$result = $this->handle_deleteform($vars);
				foreach ($result['headers'] as $key => $val) {
					header("{$key}:{$val}");
				}
				http_response_code($result['status']);
				echo $result['body'];
				return;
			} catch (\AppException $ex) {
				$error_code = $ex->getCode();
				$error_message = $ex->getMessage();
			} catch (\DbException $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			} catch (\Exception $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			}
			
			header('Content-Type:application/json');
			http_response_code($error_code);
			echo json_encode(['error_message' => $error_message]);
		});

		$router->add_route(HTTP_POST, '/:board_id/filter', function ($vars) {
			// validate CSRF token
			funcs_common_validate_csrf($_POST);

			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// only main-type boards support filtering
			if ($board_cfg['type'] !== 'main') {
				throw new \AppException('board', 'filter', 'board filtering is only supported on main-type boards', SC_BAD_REQUEST);
			}

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			$session_id = session_id();

			// validate and collect selected board IDs
			$selected = isset($_POST['boards']) && is_array($_POST['boards']) ? $_POST['boards'] : [];
			$boards = funcs_common_get_boards();
			$valid_board_ids = [];
			foreach ($selected as $bid) {
				if (isset($boards[$bid]) && $boards[$bid]['type'] !== 'main') {
					$valid_board_ids[] = $bid;
				}
			}

			replace_board_filters($session_id, $valid_board_ids);

			http_response_code(200);
		});

		$router->add_route(HTTP_POST, '/:board_id/:thread_id', function ($vars) {
			$error_code = null;
			$error_message = null;
			
			try {
				$result = $this->handle_postform($vars, 'thread');
				foreach ($result['headers'] as $key => $val) {
					header("{$key}:{$val}");
				}
				http_response_code($result['status']);
				echo $result['body'];
				return;
			} catch (\AppException $ex) {
				$error_code = $ex->getCode();
				$error_message = $ex->getMessage();
			} catch (\DbException $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			} catch (\Exception $ex) {
				$error_code = 500;
				$error_message = $ex->getMessage();
			}
			
			header('Content-Type:application/json');
			http_response_code($error_code);
			echo json_encode(['error_message' => $error_message]);
		});

		$router->add_route(HTTP_POST, '/:board_id/:post_id/hide', function ($vars) {
			// validate CSRF token
			funcs_common_validate_csrf($_POST);

			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// toggle hide
			$hide = select_hide($session_id, $board_cfg['id'], $vars['post_id']);
			if ($hide == null) {
				$hide = funcs_board_create_hide($session_id, $board_cfg['id'], $vars['post_id']);
				insert_hide($hide);
			} else {
				delete_hide($hide);
			}
			
			http_response_code(200);
		});

		$router->add_route(HTTP_POST, '/:board_id/:post_id/pin', function ($vars) {
			// validate CSRF token
			funcs_common_validate_csrf($_POST);

			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
			$session_id = session_id();

			// toggle pin
			$pin = select_pin($session_id, $board_cfg['id'], $vars['post_id']);
			if ($pin == null) {
				$pin = funcs_board_create_pin($session_id, $board_cfg['id'], $vars['post_id']);
				insert_pin($pin);
			} else {
				delete_pin($pin);
			}

			http_response_code(200);
		});

		$router->add_route(HTTP_POST, '/:board_id/:post_id/report', function ($vars) {
			// validate CSRF token
			funcs_common_validate_csrf($_POST);

			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			// validate request fields
			funcs_board_validate_report($_POST, cfg('report_types'));

			// validate captcha
			if (funcs_board_captcha_required($board_cfg, 'report')) {
				funcs_common_validate_captcha($_POST);
			}

			// get post
			$post = select_post($board_cfg['id'], $vars['post_id']);
			if ($post == null) {
				throw new \AppException('index', 'route', "post with ID /{$board_cfg['id']}/{$vars['post_id']} not found", SC_NOT_FOUND);
			}

			// create report
			$ip = funcs_common_get_client_remote_address(cfg('cloudflare'), $_SERVER);
			$reason = isset($_POST['reason']) ? trim($_POST['reason']) : '';
			$report = funcs_board_create_report($ip, $board_cfg['id'], $post['post_id'], $_POST['type'], cfg('report_types'), $reason);

			// insert report
			$inserted_report_id = insert_report($report);

			http_response_code(200);
			echo "Post reported, report ID: {$inserted_report_id}";
		});

		$router->add_route(HTTP_GET, '/:board_id/:thread_id/:post_id', function ($vars) {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				echo $this->renderer->render(__DIR__ . '/templates/components/post_preview_null.phtml', [
					'error_code' => 401,
					'error_title' => 'Unauthorized',
					'message' => "post with ID /{$board_cfg['id']}/{$vars['thread_id']}/{$vars['post_id']} access denied"
				]);
				return;
			}

			// get post
			$post = select_post($board_cfg['id'], $vars['post_id']);
			if ($post == null || ($post['parent_id'] != null && $post['parent_id'] != $vars['thread_id'])) {
				$history = select_post_history($board_cfg['id'], $vars['post_id']);
				$msg = "post with ID /{$board_cfg['id']}/{$vars['thread_id']}/{$vars['post_id']} not found";
				if ($history) {
					$msg = match (PostEvent::from($history['event'])) {
						PostEvent::Moved => "post was moved to /{$history['dst_board_id']}/{$history['dst_post_id']}/",
						PostEvent::DeletedAdmin => "post was deleted by a moderator",
						PostEvent::DeletedUser => "post was deleted by its author",
						PostEvent::Expired => "thread was deleted because it expired",
					};
				}
				echo $this->renderer->render(__DIR__ . '/templates/components/post_preview_null.phtml', [
					'error_code' => 404,
					'error_title' => 'Not Found',
					'message' => $msg
				]);
				return;
			}

			echo $this->renderer->render(__DIR__ . '/templates/components/' . ($post['parent_id'] == null ? 'post_preview_op.phtml' : 'post_preview_reply.phtml'), [
				'post' => $post
			]);
		});
	}

	private function parse_binary_form(): ?core\BinaryForm {
		if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', core\BinaryForm::CONTENT_TYPE)) {
			return null;
		}

		try {
			return new core\BinaryForm(fopen('php://input', 'rb'), (int) ini_get('max_file_uploads'), ini_parse_quantity(ini_get('upload_max_filesize')));
		} catch (\UnexpectedValueException $ex) {
			throw new \AppException('board', 'parse_binary_form', $ex->getMessage(), SC_BAD_REQUEST, $ex);
		}
	}

	private function handle_postform(array $vars, string $context) {
		// parse request body, JS clients send a binary form instead of multipart/form-data, plain HTML forms send text only
		// NOTE: $form owns the uploaded tmp files and deletes any that were not moved when this function returns
		$form = $this->parse_binary_form();
		$fields = $form?->fields ?? $_POST;
		$files = $form?->files ?: [core\BinaryForm::NO_FILE];

		// validate CSRF token
		funcs_common_validate_csrf($fields);

		// get board config
		$board_cfg = funcs_common_get_board_cfg($vars['board_id']);
	
		// check board access
		if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
			throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
		}
	
		// get user info
		$user_ip = funcs_common_get_client_remote_address(cfg('cloudflare'), $_SERVER);
		$user_is_logged_in = funcs_common_is_logged_in();
	
		// clean some request fields (UNICODE icons)
		$fields['name'] = funcs_common_clean_unicode($fields['name']);
		$fields['email'] = funcs_common_clean_unicode($fields['email']);
		$fields['subject'] = funcs_common_clean_unicode($fields['subject']);
		$fields['message'] = funcs_common_clean_unicode($fields['message']);
	
		// validate request fields
		funcs_common_validate_fields($fields, $board_cfg['fields_post']);
	
		// the board of the post form, differs from the board of the post when posting through a main-type board
		$form_board_cfg = $board_cfg;

		// if board type is 'main', get target board config
		if ($board_cfg['type'] === 'main') {
			// get board config
			$board_cfg = funcs_common_get_board_cfg($fields['board']);
		
			// do not allow posting directly on boards of type 'main'
			if ($board_cfg['type'] === 'main') {
				throw new \AppException('index', 'route', "posting on /{$board_cfg['id']}/ board is disabled", SC_BAD_REQUEST);
			}
		
			// check target board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}
		
			// validate request fields
			funcs_common_validate_fields($fields, $board_cfg['fields_post']);
		}

		// get user country, depends on the flags of the board of the post
		$user_country = funcs_board_post_country($board_cfg, funcs_common_get_client_remote_country(cfg('cloudflare'), $_SERVER));

		// staff posting with a visible capcode skip the delay checks and post filters
		$user_is_capcode = funcs_board_is_capcode_post($board_cfg, $fields);

		// validate captcha (skip for logged in users)
		// NOTE: posting through a main-type board requires a captcha if either board requires one, otherwise the main-type
		// board would bypass the captcha of the target board
		if (!$user_is_logged_in) {
			if (funcs_board_captcha_required($form_board_cfg, $context) || funcs_board_captcha_required($board_cfg, $context)) {
				funcs_common_validate_captcha($fields);
			}
		}

		// validate thread delay (skip for capcode posts and replies)
		$delay_thread = $board_cfg['delay_thread'];
		if (!$user_is_capcode && !isset($vars['thread_id']) && $delay_thread > 0) {
			$user_last_thread_by_ip = select_last_thread_by_ip($user_ip);
			if ($user_last_thread_by_ip != null) {
				$delay_in_seconds = time() - $user_last_thread_by_ip['timestamp'];
				$cooldown_in_seconds = $delay_thread - $delay_in_seconds;
				if ($delay_in_seconds < $delay_thread) {
					throw new \AppException('index', 'route', "please wait {$cooldown_in_seconds}s before making a new thread again", SC_FORBIDDEN);
				}
			}
		}
	
		// validate delay (skip for capcode posts)
		$delay = $board_cfg['delay'];
		if (!$user_is_capcode && $delay > 0) {
			$user_last_post_by_ip = select_last_post_by_ip($user_ip);
			if ($user_last_post_by_ip != null) {
				$delay_in_seconds = time() - $user_last_post_by_ip['timestamp'];
				$cooldown_in_seconds = $delay - $delay_in_seconds;
				if ($delay_in_seconds < $delay) {
					throw new \AppException('index', 'route', "please wait {$cooldown_in_seconds}s before posting again", SC_FORBIDDEN);
				}
			}
		}
	
		// cleanup expired bans
		funcs_common_cleanup_bans();
	
		// check if ip address has been banned
		$ban = select_ban($user_ip);
		if ($ban && !$user_is_logged_in) {
			funcs_board_reset_session_age();

			$ban_expires = date(cfg('dateformat'), $ban['expire']);
			throw new \AppException('index', 'route', "this ip address has been banned for reason: {$ban['reason']}. the ban will expire on {$ban_expires}", SC_FORBIDDEN);
		}
	
		// delete threads whose deletion time has passed, a reply to an expired thread must not be accepted
		funcs_board_delete_expired_threads($board_cfg['id']);

		// get thread if replying
		$thread_id = null;
		if (isset($vars['thread_id'])) {
			$parent = select_post($board_cfg['id'], $vars['thread_id']);
			if ($parent == null || $parent['parent_id'] != null) {
				throw new \AppException('index', 'route', "thread with ID /{$board_cfg['id']}/{$vars['thread_id']} not found", SC_NOT_FOUND);
			} else {
				if ($parent['locked'] !== 0 && !$user_is_logged_in) {
					throw new \AppException('index', 'route', "thread with ID /{$board_cfg['id']}/{$vars['thread_id']} is locked", SC_FORBIDDEN);
				}
		
				$thread_id = $parent['post_id'];
			}
		}

		// run post filters on the subject and message (skip for capcode posts)
		if (!$user_is_capcode) {
			$filter_result = core\PostFilter::apply(select_enabled_post_filters($board_cfg['id']), $fields);

			foreach ($filter_result->errors as $filter_error) {
				error_log("post-filter: {$filter_error}");
			}

			$filter = $filter_result->blocked_by;
			if ($filter !== null && $filter['action'] === core\PostFilterAction::Ban->value) {
				$filter_reason = $filter['reason'] ?? '';
				$filter_duration = (int) $filter['duration'];
				insert_ban($user_ip, $user_ip, $filter_duration, funcs_common_clean_field($filter_reason), "Filter #{$filter['id']}");
				insert_log(time(), 'post-filter', "post-filter: blocked post on /{$board_cfg['id']}/"); // no filter details, logs are public

				// NOTE: the session age limits every POST request, a reset would lock staff out of the manage page
				if (!$user_is_logged_in) {
					funcs_board_reset_session_age();
				}

				$ban_expires = date(cfg('dateformat'), time() + $filter_duration);
				throw new \AppException('index', 'route', "this ip address has been banned for reason: {$filter_reason}. the ban will expire on {$ban_expires}", SC_FORBIDDEN);
			} else if ($filter !== null) {
				insert_log(time(), 'post-filter', "post-filter: blocked post on /{$board_cfg['id']}/"); // no filter details, logs are public

				throw new \AppException('index', 'route', $filter['reason'] ?? 'this post is not allowed', SC_FORBIDDEN);
			}

			$fields = $filter_result->fields;

			funcs_common_validate_fields($fields, $board_cfg['fields_post']);
		}

		// let plugins reject the post, a hook throws an \AppException to reject it
		$this->app?->run_hooks('board.post.validate', $board_cfg, $fields, $user_ip, $user_is_capcode);

		if (!isset($board_cfg['text']) || $board_cfg['text'] == false) {
			// validate request file
			$embed = strlen(trim($fields['embed'])) > 0;
			$spoiler = isset($fields['spoiler']) && $fields['spoiler'] == true ? true : false;
			$no_file_ok = ($thread_id != null || $embed) ? true : $board_cfg['nofileok'];
			$file_info = funcs_board_validate_upload($files[0], $no_file_ok, $spoiler, $board_cfg['mime_ext_types'], $board_cfg['maxkb'] * 1000);
			$is_file_or_embed = $embed || $file_info != null;
		
			// validate request message + file or embed
			if (strlen(trim($fields['message'])) === 0 && !$is_file_or_embed) {
				throw new \AppException('index', 'route', 'message and file or embed cannot both be null', SC_BAD_REQUEST);
			}
		
			// check md5 file collisions
			$file_collisions = [];
			if ($file_info != null) {
				$file_collisions = select_files_by_md5($file_info['md5']);
			}
		
			// upload file or embed url
			if (!$embed) {
				// handle .tgkr png and thumb
				if (isset($file_info) && $file_info['mime'] === 'application/x-tegaki') {
					$file_info_tgk_png = funcs_board_validate_upload($files[1], false, $spoiler, ['image/png' => ['png']], $board_cfg['maxkb'] * 1000);
					$file_info['tgk_png_info'] = $file_info_tgk_png;
				}
				$file = funcs_board_execute_upload($file_info, $file_collisions, $spoiler, $board_cfg['max_width'], $board_cfg['max_height']);
			} else {
				$file = funcs_board_execute_embed($fields['embed'], $board_cfg['embed_types'], $board_cfg['max_width'], $board_cfg['max_height']);
				$file_info = null;
			}
		} else {
			// validate request message
			if (strlen(trim($fields['message'])) === 0) {
				throw new \AppException('index', 'route', 'message cannot be null', SC_BAD_REQUEST);
			}
		
			$file = [
				'file'                => '',
				'file_rendered'       => '',
				'file_hex'            => '',
				'file_original'       => '',
				'file_size'           => 0,
				'file_size_formatted' => '',
				'file_mime'           => null,
				'file_meta'			  => null,
				'image_width'         => 0,
				'image_height'        => 0,
				'thumb'               => '',
				'thumb_width'         => 0,
				'thumb_height'        => 0,
				'audio_album'         => null,
				'embed'               => 0
			];
			$file_info = null;
		}

		// check the stored files of the upload (and the drawing of a tegaki replay) against banned hashes before the post is created
		// NOTE: the stored (processed) files are checked as banned hashes are computed from stored files
		if (isset($file_info) && isset($file)) {
			$file_scanner_match = null;
			try {
				foreach (funcs_common_get_file_scanner_paths($file) as $file_scanner_path) {
					$file_scanner_match = $this->file_scanner->check($file_scanner_path);
					if ($file_scanner_match !== null) {
						break;
					}
				}
			} catch (integrations\FileScannerException $e) {
				// fail open, an unavailable file scanner must not prevent posting
				error_log('file-scanner: check failed: ' . $e->getMessage());
				$file_scanner_match = null;
			}

			if ($file_scanner_match !== null) {
				// create and insert log row
				$file_scanner_similarity = round($file_scanner_match->similarity * 100.0, 2);
				$file_scanner_log_msg = "file-scanner: rejected upload on /{$board_cfg['id']}/, matched {$file_scanner_match->algorithm} hash #{$file_scanner_match->id} (content type: {$file_scanner_match->content_type->value}), similarity: {$file_scanner_similarity}%";
				insert_log(time(), 'file-scanner', $file_scanner_log_msg);

				// delete the stored files, unless the upload reused the existing file of another post
				if (empty($file_collisions)) {
					funcs_common_delete_post_files($file + ['board_id' => $board_cfg['id'], 'post_id' => null]);
				}

				throw new \AppException('index', 'route', 'this file is not allowed', SC_FORBIDDEN);
			}
		}

		// create post
		$post = funcs_board_create_post($user_ip, $user_country, $board_cfg, $thread_id, isset($parent) ? $parent['salt'] : null, $file_info, $file, $fields);
	
		// generate unique post_id on current board
		init_post_auto_increment($post['board_id']);
		$post['post_id'] = generate_post_auto_increment($post['board_id']);
	
		// insert post
		$inserted_post_id = insert_post($post);

		// let plugins know of the post
		$this->app?->run_hooks('board.post.created', $board_cfg, $post, $fields);
	
		// bump thread, threads marked for deletion are not bumped
		$email_split = array_map(fn($val): string => strtolower($val), explode(' ', $post['email']));
		$thread_bumped = false;
		if ($post['parent_id'] != null && !in_array('sage', $email_split) && $parent['expires'] === null) {
			$thread_replies_n = count_posts('NULL', $post['board_id'], $post['parent_id'], false);
			if ($thread_replies_n <= $board_cfg['max_replies']) {
				$thread_bumped = bump_thread($post['board_id'], $post['parent_id']);
			}
		}

		// mark the threads pushed past 'max_threads' by a new thread for deletion
		if ($thread_id == null) {
			funcs_board_mark_threads($board_cfg);
		}

		// delete threads whose deletion time has passed (right away if 'expire_after' is 0)
		funcs_board_delete_expired_threads($board_cfg['id']);

		// anonymize board
		$anonymize_after = cfg('anonymize_after');
		if ($anonymize_after > 0) {
			anonymize_posts_after($anonymize_after);
		}
	
		// handle noko
		$redirect_url = '/' . $board_cfg['id'] . '/';
		if (in_array('noko', $email_split) || $board_cfg['alwaysnoko']) {
			$redirect_url .= ($post['parent_id'] == null ? $inserted_post_id : $post['parent_id']) . '/#' . $post['board_id'] . '-' . $inserted_post_id;
		}

		return [
			'headers' => [
				'Content-Type' => 'application/json'
			],
			'status' => 200,
			'body' => json_encode(['redirect_url' => $redirect_url]),
		];
	}

	private function handle_deleteform(array $vars) {
		// validate CSRF token
		funcs_common_validate_csrf($_POST);

		// get board config
		$board_cfg = funcs_common_get_board_cfg($vars['board_id']);

		// check board access
		if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
			throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
		}

		// validate request fields
		funcs_common_validate_fields($_POST, [
			'password'  => ['required' => true, 'type' => 'string', 'max_len' => 64],
			'delete'    => ['required' => true, 'type' => 'array'],
			'fileonly'  => ['required' => false, 'type' => 'string', 'max_len' => 1]
		]);

		// delete only the files of the posts, the posts are kept
		$file_only = isset($_POST['fileonly']) && $_POST['fileonly'] === '1';
		$redirect_url = null;

		// loop over each post, check pass and mark as deleted
		foreach ($_POST['delete'] as $val) {
			// parse board id and post id
			$delete_parsed = explode('/', $val);
			$delete_board_id = $delete_parsed[0];
			$delete_post_id = intval($delete_parsed[1]);

			// get board config
			$board_cfg = funcs_common_get_board_cfg($delete_board_id);

			// check board access
			if (!funcs_board_check_access($board_cfg, funcs_common_get_role())) {
				throw new \AppException('index', 'route', 'access denied', SC_UNAUTHORIZED);
			}

			// get post
			$post = select_post($delete_board_id, $delete_post_id);
			if ($post == null || $post['password'] == null) {
				continue;
			}

			// verify password
			if (funcs_common_verify_password($_POST['password'], $post['password']) !== true) {
				throw new \AppException('index', 'route', "invalid password for post with ID /{$delete_board_id}/{$delete_post_id}", SC_FORBIDDEN);
			}

			if ($file_only) {
				// return to the thread of the post, the post is still there
				$redirect_url = '/' . $post['board_id'] . '/' . ($post['parent_id'] ?? $post['post_id']) . '/#' . $post['board_id'] . '-' . $post['post_id'];

				// posts without a file are skipped
				if (empty($post['file'])) {
					continue;
				}

				// a thread must keep its file (or embed) on boards that require one on new threads
				if (!funcs_board_can_delete_file_only($board_cfg, $post)) {
					throw new \AppException('index', 'route', "the file of thread /{$delete_board_id}/{$delete_post_id} cannot be deleted, threads on /{$board_cfg['id']}/ require a file or an embed", SC_FORBIDDEN);
				}

				// unlink the files (unless other posts use them) and clear the file of the post
				$warnings = funcs_common_delete_post_files($post);
				if (!clear_post_files($post['board_id'], $post['post_id'])) {
					$warnings[] = "failed to clear files of post /{$post['board_id']}/{$post['post_id']}/";
				}
				if ($warnings) {
					throw new \AppException('index', 'route', "failed to delete the file of post with ID /{$delete_board_id}/{$delete_post_id}", SC_INTERNAL_ERROR);
				}

				continue;
			}

			// record post history
			insert_post_history($post['board_id'], $post['post_id'], $post['parent_id'], PostEvent::DeletedUser->value);

			if ($post['parent_id'] == null) {
				// thread: clear OP content and files, leave thread and replies intact
				$warnings = funcs_common_clear_post($post['board_id'], $post['post_id'], '<span class="deleted">(THREAD DELETED BY OP)</span>');
				if ($warnings) {
					throw new \AppException('index', 'route', "failed to clear post with ID /{$delete_board_id}/{$delete_post_id}", SC_INTERNAL_ERROR);
				}
			} else {
				// reply: delete post entirely
				$warnings = funcs_common_delete_post($post['board_id'], $post['post_id']);
				if ($warnings) {
					throw new \AppException('index', 'route', "failed to delete post with ID /{$delete_board_id}/{$delete_post_id}", SC_INTERNAL_ERROR);
				}

				// debump thread if reply count falls back within limits
				$thread_replies_n = count_posts('NULL', $post['board_id'], $post['parent_id'], false);
				if ($thread_replies_n <= $board_cfg['max_replies']) {
					bump_thread($post['board_id'], $post['parent_id']);
				}
			}
		}

		return [
			'headers' => [
				'Content-Type' => 'application/json'
			],
			'status' => 200,
			'body' => json_encode(['redirect_url' => $redirect_url ?? '/' . $board_cfg['id'] . '/']),
		];
	}

	public function get_name(): string
	{
		return 'board';
	}

	public function get_index(): string
	{
		return '';
	}
}

return new BoardModule();
