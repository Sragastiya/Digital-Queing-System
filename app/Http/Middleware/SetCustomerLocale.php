<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetCustomerLocale
{
    public const SUPPORTED = ['id', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('staf') || $request->is('staf/*')) {
            App::setLocale('id');

            return $next($request);
        }

        $requested = $request->query('lang');
        if (is_string($requested) && in_array($requested, self::SUPPORTED, true)) {
            $request->session()->put('customer_locale', $requested);
            App::setLocale($requested);

            return $next($request);
        }

        $locale = $request->session()->get('customer_locale', 'id');
        App::setLocale(in_array($locale, self::SUPPORTED, true) ? $locale : 'id');

        return $next($request);
    }
}
