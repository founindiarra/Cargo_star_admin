<?php
/**
 * ROUTEUR — API DASHBOARD WEB
 *
 * Table de routage explicite : méthode + motif → fonction. Les segments
 * variables s'écrivent `{id}` et arrivent au contrôleur dans l'ordre.
 *
 *   $router->get('users/{id}', fn ($id) => UserController::show((int) $id));
 *
 * Aucune magie, aucune découverte automatique : la liste des routes se lit
 * d'un coup d'œil dans index.php, et une route absente se voit tout de suite.
 */

declare(strict_types=1);

namespace Core;

final class Router
{
    /** @var array<int, array{method: string, segments: array<int, string>, handler: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function patch(string $pattern, callable $handler): void
    {
        $this->add('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, callable $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [
            'method'   => $method,
            'segments' => $pattern === '' ? [] : explode('/', trim($pattern, '/')),
            'handler'  => $handler,
        ];
    }

    /**
     * Cherche la route correspondante et l'exécute.
     *
     * Si le chemin correspond mais pas la méthode, on répond 405 plutôt que
     * 404 : « cette route existe, mais pas avec ce verbe » est un diagnostic
     * autrement plus utile que « introuvable ».
     */
    public function dispatch(string $method, string $path): never
    {
        $parts = $path === '' ? [] : explode('/', $path);
        $pathExists = false;

        foreach ($this->routes as $route) {
            $params = $this->match($route['segments'], $parts);
            if ($params === null) {
                continue;
            }

            $pathExists = true;
            if ($route['method'] !== $method) {
                continue;
            }

            ($route['handler'])(...$params);
            Response::ok(null); // filet : un contrôleur répond toujours lui-même
        }

        if ($pathExists) {
            Response::fail(
                'method_not_allowed',
                "La méthode {$method} n'est pas acceptée sur « /{$path} ».",
                405,
            );
        }

        Response::fail('route_inconnue', "Route inconnue : /{$path}", 404);
    }

    /**
     * @param array<int, string> $segments
     * @param array<int, string> $parts
     * @return array<int, string>|null  paramètres capturés, ou null si aucune correspondance
     */
    private function match(array $segments, array $parts): ?array
    {
        if (count($segments) !== count($parts)) {
            return null;
        }

        $params = [];
        foreach ($segments as $index => $segment) {
            if (str_starts_with($segment, '{')) {
                $params[] = $parts[$index];
                continue;
            }
            if ($segment !== $parts[$index]) {
                return null;
            }
        }

        return $params;
    }

    /** Liste lisible des routes — utile dans la réponse d'accueil. */
    public function inventory(): array
    {
        return array_map(
            static fn (array $r) => $r['method'] . ' /' . implode('/', $r['segments']),
            $this->routes,
        );
    }
}
