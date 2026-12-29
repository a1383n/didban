<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AuditOperations
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->admin, 403);
        $response = $next($request);
        if ($response->isRedirection() && ! $request->session()->has('errors')) {
            DB::table('audits')->insert(['user_id' => $request->user()->id, 'action' => $request->route()?->getName().'.'.$request->route('operation'), 'resource' => $request->route('id') ?? $request->integer('id'), 'created_at' => now()]);
        }

        return $response;
    }
}
