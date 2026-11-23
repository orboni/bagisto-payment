<?php

namespace Orboni\Bagisto\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Orboni\Bagisto\Settings;
use Symfony\Component\HttpFoundation\Response;

/**
 * The settings page never prints a saved secret, so its fields come back
 * empty: an empty one is taken out of the request and the saved value stays.
 * One that is filled in must look like what it is.
 */
class KeepSavedSecrets
{
    private const FIELDS = [
        'secret_key' => [Settings::SECRET_KEY, 'orboni::app.admin.bad-secret-key'],
        'webhook_secret' => [Settings::WEBHOOK_SECRET, 'orboni::app.admin.bad-webhook-secret'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $fields = $request->isMethod('POST') ? $request->input('sales.payment_methods.orboni') : null;
        if (! is_array($fields)) {
            return $next($request);
        }

        $sales = (array) $request->input('sales');
        foreach (self::FIELDS as $name => [$pattern, $message]) {
            if (! array_key_exists($name, $fields)) {
                continue;
            }
            $value = is_string($fields[$name]) ? trim($fields[$name]) : '';
            if ($value === '') {
                unset($sales['payment_methods']['orboni'][$name]);

                continue;
            }
            if (preg_match($pattern, $value) !== 1) {
                throw ValidationException::withMessages(["sales.payment_methods.orboni.$name" => trans($message)]);
            }
            $sales['payment_methods']['orboni'][$name] = $value;
        }
        $request->merge(['sales' => $sales]);

        return $next($request);
    }
}
