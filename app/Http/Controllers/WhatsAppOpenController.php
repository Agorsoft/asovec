<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\WhatsAppOpenTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WhatsAppOpenController
{
    public function __invoke(Request $request): Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ];

        $url = WhatsAppOpenTicket::resolve(User::current(), $request->query('ticket'), $request->session()->getId());

        if ($url === null) {
            return response('No se puede abrir WhatsApp. Regresa a AsoVec y vuelve a preparar el mensaje.', 403, $headers);
        }

        $response = new RedirectResponse($url, 302, $headers);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
