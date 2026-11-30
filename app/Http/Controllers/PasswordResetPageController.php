<?php

namespace App\Http\Controllers;

use App\Services\PasswordResetLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PasswordResetPageController extends Controller
{
    public function show(string $token, PasswordResetLinks $links): Response
    {
        return $this->page(['token' => $token, 'valid' => $links->valid($token)]);
    }

    public function submit(Request $request, string $token, PasswordResetLinks $links): Response
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'max:72', 'confirmed']]);
        if (! $links->reset($token, $data['password'])) {
            return $this->page(['valid' => false]);
        }
        return $this->page(['success' => true]);
    }

    private function page(array $data): Response
    {
        return response()->view('password-reset', $data)
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
}
