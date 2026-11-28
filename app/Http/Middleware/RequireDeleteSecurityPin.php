<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\SettingController;
use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class RequireDeleteSecurityPin
{
    /**
     * Enforce Super Level Delete Security PIN server-side on destructive DELETE endpoints
     * whenever `delete_security_pin` is configured in store settings.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configured = trim((string) Setting::get('delete_security_pin', ''));
        if ($configured === '') {
            return $next($request);
        }

        $directPin = trim((string) (
            $request->header('X-Delete-Pin')
            ?? $request->input('delete_security_pin')
            ?? $request->input('delete_pin')
            ?? ''
        ));
        if ($directPin !== '' && SettingController::verifyDeletePinValue($directPin)) {
            return $next($request);
        }

        $grantToken = trim((string) (
            $request->header('X-Delete-Pin-Token')
            ?? $request->input('delete_pin_token')
            ?? ''
        ));
        if ($grantToken !== '') {
            $caller = User::resolveFromRequest($request) ?? $request->user();
            if ($caller && Cache::get(SettingController::deletePinGrantCacheKey((int) $caller->id, $grantToken)) === true) {
                return $next($request);
            }
        }

        return response()->json([
            'status' => 'error',
            'code' => 'DELETE_PIN_REQUIRED',
            'message' => 'Super Level Delete Security PIN verification is required for this destructive action.',
        ], 403);
    }
}
