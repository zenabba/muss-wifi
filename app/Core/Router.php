<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<int, array{0:string,1:string,2:callable|array,3:array}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->routes[] = [$method, $pattern, $handler, $middleware];
    }

    public function get(string $p, callable|array $h, array $m = []): void { $this->add('GET', $p, $h, $m); }
    public function post(string $p, callable|array $h, array $m = []): void { $this->add('POST', $p, $h, $m); }

    public function dispatch(string $method, string $path): void
    {
        $allowed = false;
        foreach ($this->routes as [$m, $pattern, $handler, $middleware]) {
            $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }
            $allowed = true;
            if ($m !== $method) {
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            foreach ($middleware as $mw) {
                Middleware::run($mw);
            }
            if (is_array($handler)) {
                [$class, $action] = $handler;
                (new $class())->$action(...array_values($params));
            } else {
                $handler(...array_values($params));
            }
            return;
        }
        Response::abort($allowed ? 405 : 404, $allowed ? 'Méthode non autorisée' : 'Page introuvable');
    }
}
