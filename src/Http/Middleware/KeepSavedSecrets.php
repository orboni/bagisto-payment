<?php

namespace Orboni\Bagisto\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Orboni\Bagisto\Settings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saving the admin's settings, and nothing else (the service provider adds it
 * to that one route). The settings page never prints a saved secret, so its
 * fields come back empty: an empty one is taken out of the request and the
 * saved value stays. One that is filled in must look like what it is, and is
 * saved encrypted.
 */
class KeepSavedSecrets
{
    public const ROUTE = 'admin.configuration.store';

    private const FIELDS = [
        'secret_key' => [Settings::SECRET_KEY, 'orboni::app.admin.bad-secret-key'],
        'webhook_secret' => [Settings::WEBHOOK_SECRET, 'orboni::app.admin.bad-webhook-secret'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $fields = $request->input('sales.payment_methods.orboni');
        if (! is_array($fields)) {
            return $next($request);
        }

        $sales = (array) $request->input('sales');
        $save = $errors = [];
        foreach (self::FIELDS as $name => [$pattern, $message]) {
            $value = is_string($fields[$name] ?? null) ? trim($fields[$name]) : '';
            unset($sales['payment_methods']['orboni'][$name]);

            if ($value === '') {
                continue;
            }
            if (preg_match($pattern, $value) === 1) {
                $save[$name] = Crypt::encryptString($value);
            } else {
                $errors["sales.payment_methods.orboni.$name"] = trans($message);
            }
        }

        if ($errors !== []) {
            // The form comes back with what was typed in it, kept in the session: never a secret.
            $request->merge(['sales' => $sales]);

            throw ValidationException::withMessages($errors);
        }

        foreach ($save as $name => $value) {
            $sales['payment_methods']['orboni'][$name] = $value;
        }
        $request->merge(['sales' => $sales]);

        return $next($request);
    }
}
