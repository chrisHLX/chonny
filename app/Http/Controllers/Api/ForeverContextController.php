<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Services\ContextLibrary;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/forever/context (2026-12-16): Blizzard's Forever posts for the desktop app's From Blizzard
 * tab and the marks on its item pages (ContextLibrary::forApp, docs/context.md). The app pulls them
 * from here as it pulls its retail pages; the addon never carries them, so they cost WoW no memory
 * (Chriso). What Blizzard said is public, so no key; an ETag lets an unchanged copy answer 304.
 */
class ForeverContextController extends Controller
{
    public function __invoke(Request $request, ContextLibrary $context): Response
    {
        $body = json_encode(['status' => 'ok', 'posts' => $context->forApp()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = response($body, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache'])
            ->setEtag(md5((string) $body));
        $response->isNotModified($request);

        return $response;
    }
}
