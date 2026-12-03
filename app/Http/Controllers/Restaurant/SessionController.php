<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuthenticateRequest;
use App\Http\Requests\CompletePasswordResetRequest;
use App\Http\Requests\RegisterAccountRequest;
use App\Http\Requests\SendPasswordResetLinkRequest;
use App\Services\Identidad\AutenticacionService;
use App\Services\Identidad\RecuperacionClaveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SessionController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->boolean('staff')) {
            return redirect()->route('admin.home');
        }

        return Inertia::render('Restaurant/Auth', ['register' => false, 'staff' => false]);
    }

    public function registration(): Response
    {
        return Inertia::render('Restaurant/Auth', ['register' => true, 'staff' => false]);
    }

    public function login(AuthenticateRequest $request, AutenticacionService $autenticacion): RedirectResponse
    {
        $datos = $request->validated();
        if (! empty($datos['remember'])) {
            config(['session.lifetime' => max((int) config('session.lifetime', 120), 43200)]);
        }
        $autenticacion->iniciarSesionWeb($request, $datos['email'], $datos['password'], false);
        $request->session()->put('desego_remember', ! empty($datos['remember']));

        return redirect('/cuenta');
    }

    public function staffLogin(AuthenticateRequest $request, AutenticacionService $autenticacion): RedirectResponse
    {
        $datos = $request->validated();
        if (! empty($datos['remember'])) {
            config(['session.lifetime' => max((int) config('session.lifetime', 120), 43200)]);
        }
        $autenticacion->iniciarSesionWeb($request, $datos['email'], $datos['password'], true);
        $request->session()->put('desego_remember', ! empty($datos['remember']));

        return new RedirectResponse('/admin', 303);
    }

    public function forgotPassword(): Response
    {
        return Inertia::render('Restaurant/Auth', ['forgot' => true]);
    }

    public function resetPasswordForm(Request $request): Response
    {
        return Inertia::render('Restaurant/Auth', ['reset' => true, 'token' => (string) $request->query('token', '')]);
    }

    public function sendResetLink(SendPasswordResetLinkRequest $request, RecuperacionClaveService $recuperacion): RedirectResponse
    {
        $mensaje = $recuperacion->solicitarEnlace($request->validated()['email']);

        return back()->with('success', $mensaje);
    }

    public function resetPassword(CompletePasswordResetRequest $request, RecuperacionClaveService $recuperacion): RedirectResponse
    {
        $datos = $request->validated();
        $recuperacion->restablecerClave($datos['token'], $datos['password']);

        return redirect()->route('restaurant.login')->with('success', 'Tu contrasena se restablecio correctamente.');
    }

    public function register(RegisterAccountRequest $request, AutenticacionService $autenticacion): RedirectResponse
    {
        $autenticacion->registrarCliente($request, $request->validated());

        return redirect('/cuenta')->with('success', 'Tu cuenta ya esta lista.');
    }

    public function logout(Request $request, AutenticacionService $autenticacion): RedirectResponse
    {
        $actor = $autenticacion->cerrarSesionWeb($request);
        $destino = trim((string) $request->input('redirect', ''));
        if ($destino !== '' && str_starts_with($destino, '/') && ! str_starts_with($destino, '//') && ! str_contains($destino, '\\')) {
            return redirect($destino);
        }

        return redirect($actor?->esPersonal() ? route('admin.home') : '/');
    }
}
