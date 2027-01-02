<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->user() || ! AuditLogger::$enabled || $request->routeIs('audit-logs.*')
            || $request->isMethod('HEAD') || $request->prefetch()) {
            return $response;
        }

        $download = $response->headers->has('Content-Disposition');
        if ($request->isMethod('GET')) {
            // Do not turn background polling, lookups or partial reloads into page visits.
            if (! $response->isSuccessful() || (! $download && ($request->ajax() || $request->boolean('partial')
                || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')))) {
                return $response;
            }
            $event = $download ? 'downloaded' : 'viewed';
        } else {
            if ($request->attributes->get('audit.recorded') || $response->getStatusCode() >= 400
                || ($response->isRedirect() && ($request->session()->has('errors') || $request->session()->has('error')))) {
                return $response;
            }
            $event = $download ? 'downloaded' : 'action';
        }

        $model = collect($request->route()->parameters())->last(fn ($item) => $item instanceof Model);
        // Only route metadata and bound models, never the request body, URL or query string.
        AuditLogger::record($event, $model);

        return $response;
    }
}
