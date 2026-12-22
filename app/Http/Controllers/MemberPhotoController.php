<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Support\MemberPhoto;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MemberPhotoController
{
    public function show(Member $member): BinaryFileResponse
    {
        return $this->send($member, false);
    }

    public function download(Member $member): BinaryFileResponse
    {
        return $this->send($member, true);
    }

    private function send(Member $member, bool $download): BinaryFileResponse
    {
        abort_unless(MemberPhoto::canView(), 403);
        $path = MemberPhoto::path($member);
        abort_if($path === null, 404);
        $mime = MemberPhoto::mime($path);
        abort_if($mime === null, 404);

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'",
            'Referrer-Policy' => 'no-referrer',
        ];

        $response = $download
            ? response()->download($path, MemberPhoto::downloadName($member, $mime), $headers)
            : response()->file($path, $headers);

        // BinaryFileResponse defaults to public caching; explicitly override it.
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
