<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/**
 * Serves the built React application (frontend/dist, copied into backend/public by
 * deploy/sync-frontend.sh) for browser routes such as /login or /staff/concerns/12,
 * so a page refresh works on the same origin as the API.
 *
 * Only reached for paths that are not API, Sanctum, health, asset, or file paths
 * (see routes/web.php). Without a build, "/" keeps the Laravel welcome page and
 * every other path is a 404, as before.
 */
class SpaController extends Controller
{
    /**
     * The policy suits the Vite build: scripts and styles from this origin, the Inter
     * font from Google Fonts, image previews from blob: URLs, and API calls to this
     * origin only. React sets inline styles through the DOM, which CSP allows; the
     * 'unsafe-inline' style source covers libraries that inject style elements.
     */
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; "
        ."script-src 'self'; "
        ."style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        ."font-src 'self' https://fonts.gstatic.com data:; "
        ."img-src 'self' data: blob:; "
        ."connect-src 'self'; "
        ."object-src 'none'; "
        ."base-uri 'self'; "
        ."form-action 'self'; "
        ."frame-ancestors 'none'";

    public function __invoke(Request $request): Response
    {
        $index = (string) config('barangayassist.spa.index');

        if (! File::isFile($index)) {
            abort_unless($request->path() === '/', 404);

            return response(view('welcome'));
        }

        return response(File::get($index), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // The page names the hashed asset files of the current build: always revalidate it.
            'Cache-Control' => 'no-cache, private',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
        ]);
    }
}
