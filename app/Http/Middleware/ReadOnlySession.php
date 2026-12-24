<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SessionHandlerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prevent read-only polling/lookup endpoints from rewriting an unchanged session
 * snapshot back to storage and clobbering concurrent mutations (lost updates).
 */
class ReadOnlySession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $originalId = $session->getId();
        $originalAttributes = $session->all();

        $response = $next($request);

        if (
            method_exists($session, 'isStarted')
            && method_exists($session, 'getHandler')
            && method_exists($session, 'setHandler')
            && $session->isStarted()
            && $session->getId() === $originalId
            && $session->all() === $originalAttributes
        ) {
            $inner = $session->getHandler();
            $restore = static function () use ($session, $inner): void {
                $session->setHandler($inner);
            };
            $session->setHandler(new class($inner, $restore) implements SessionHandlerInterface
            {
                public function __construct(
                    private readonly SessionHandlerInterface $inner,
                    private readonly \Closure $restore,
                ) {
                }

                public function open(string $path, string $name): bool
                {
                    return $this->inner->open($path, $name);
                }

                public function close(): bool
                {
                    return $this->inner->close();
                }

                public function read(string $id): string|false
                {
                    return $this->inner->read($id);
                }

                public function write(string $id, string $data): bool
                {
                    ($this->restore)();

                    return true;
                }

                public function destroy(string $id): bool
                {
                    return $this->inner->destroy($id);
                }

                public function gc(int $max_lifetime): int|false
                {
                    return $this->inner->gc($max_lifetime);
                }
            });
        }

        return $response;
    }
}
