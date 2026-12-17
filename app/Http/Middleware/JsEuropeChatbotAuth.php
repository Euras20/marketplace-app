<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class JsEuropeChatbotAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('services.jseurope_chatbot.api_key')
            ?? env('JSEUROPE_CHATBOT_API_KEY');

        if (empty($expected)) {
            abort(503, 'Chatbot API key is not configured.');
        }

        $provided = $request->header('X-API-Key')
            ?? $request->bearerToken();

        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            abort(401, 'Invalid or missing API key.');
        }

        return $next($request);
    }
}
