<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AgentPayload
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if((int) $request->header('Content-Length') > 65536 || strlen($request->getContent()) > 65536, 413);
        abort_if($request->getContent() !== '' && ! $request->isJson(), 415);

        return $next($request);
    }
}
