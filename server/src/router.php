<?php
declare(strict_types=1);

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, bool $public = false): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler, $public];
    }

    public function get(string $p, callable $h, bool $public = false): void { $this->add('GET', $p, $h, $public); }
    public function post(string $p, callable $h, bool $public = false): void { $this->add('POST', $p, $h, $public); }
    public function delete(string $p, callable $h, bool $public = false): void { $this->add('DELETE', $p, $h, $public); }

    /** @param callable $auth called before every non-public route; returns the user */
    public function dispatch(string $method, string $path, callable $auth): never
    {
        $allowed = false;
        foreach ($this->routes as [$m, $regex, $handler, $public]) {
            if (!preg_match($regex, $path, $match)) continue;
            if ($m !== $method) { $allowed = true; continue; }
            $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            $user = $public ? null : $auth();
            $handler($params, $user);
            no_content(); // handlers normally exit via json_response()
        }
        throw new HttpError($allowed ? 405 : 404, $allowed ? 'Method not allowed' : 'Not found');
    }
}
