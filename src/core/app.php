<?php

namespace minichan\core;

use Closure;

require_once __ROOT__ . '/common/constants.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/module.php';
require_once __DIR__ . '/plugin.php';

class App
{
	/**
	 * Summary of router
	 * @var Router
	 */
	private Router $router;

	/**
	 * Summary of hooks
	 * @var Closure[]
	 */
	private array $hooks;

	/**
	 * Summary of modules
	 * @var Module[]
	 */
	private array $modules;

	/**
	 * Summary of plugins
	 * @var Plugin[]
	 */
	private array $plugins;

	public function __construct($modules, $plugins, array $middlewares = [])
	{
		$this->router = new Router();
		foreach ($middlewares as $middleware)
		{
			$this->router->add_middleware($middleware);
		}
		$this->hooks = [];
		$this->modules = [];
		foreach ($modules as $module_name)
		{
			$module = require __ROOT__ . "/modules/{$module_name}/module.php";
			$module->init($this);
			$module->register_middleware($this->router);
			$module->register_routes($this->router);
			$this->modules[] = $module;
		}
		$this->plugins = [];
		foreach ($plugins as $plugin_name)
		{
			$plugin = require __ROOT__ . "/plugins/{$plugin_name}/plugin.php";

			$missing = $this->get_missing_dependencies($plugin);
			if (count($missing) > 0) {
				error_log("app: plugin '{$plugin->get_name()}' is not loaded, it depends on " . implode(', ', $missing) . ' which are not loaded');
				continue;
			}

			$plugin->init($this);
			$plugin->register_routes($this->router);
			$plugin->register_hooks($this);
			$this->plugins[] = $plugin;
		}
	}

	public function process_request(string $req_method, string $req_uri)
	{
		$this->router->match_route($req_method, $req_uri);
	}

	public function add_hook(string $name, Closure $hook): void
	{
		if (!isset($this->hooks[$name]))
			$this->hooks[$name] = [];

		$this->hooks[$name][] = $hook;
	}

	public function run_hooks(string $name, mixed ...$args): void
	{
		if (!isset($this->hooks[$name])) return;

		foreach ($this->hooks[$name] as $hook)
			call_user_func($hook, ...$args);
	}

	public function get_router(): Router
	{
		return $this->router;
	}

	public function get_hooks(): array
	{
		return $this->hooks;
	}

	public function get_modules(): array
	{
		return $this->modules;
	}

	public function get_plugins(): array
	{
		return $this->plugins;
	}

	private function get_missing_dependencies(Plugin $plugin): array
	{
		$loaded = array_map(fn(Module|Plugin $x) => $x->get_name(), [...$this->modules, ...$this->plugins]);

		return array_values(array_diff($plugin->get_dependencies(), $loaded));
	}
}
