<?php

namespace App\Http\Middleware;

use App\Services\SupportRealtime;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublishSupportChanges
{
    public const ATTRIBUTE = 'support_changes';

    public function __construct(private readonly SupportRealtime $realtime) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($response->isSuccessful()) {
            $this->realtime->notify($request->attributes->get(self::ATTRIBUTE, []));
        }
    }
}
