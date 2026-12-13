<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the package's own compiled CSS from `resources/dist`, following
 * the theming decision: "files ship inside the package and are served from it".
 *
 * Why a controller and not a `public/` file: the package is a library — it
 * owns no document root — and the `audit-trail-assets` publish tag (which
 * copies `resources/dist/*` to `public/vendor/audit-trail/`) is a separate
 * opt-in. Until a host publishes, `ui.assets = auto|package` points the
 * standalone layout at this route so the dashboard still renders with its
 * mandatory base CSS instead of unstyled markup.
 *
 * Safety (this is the only package route that streams a file):
 * - the `{file}` parameter is regex-constrained at the route to
 * `[A-Za-z0-9._-]+\.css` (no slashes, so no path traversal in the name),
 * - the resolved `realpath()` must stay inside `resources/dist` (defense in
 * depth against symlinks), and only files that actually exist are read,
 * - the response is always `text/css` + `nosniff`, never a host-supplied
 * content type, and it carries no user data — so it needs no auth and no
 * session middleware.
 *
 * @internal Concrete controller backing one package-static asset route
 * the stable surface is the route name
 * `audit-trail.asset` and the delivered file names.
 */
final class AuditAssetController
{
    /** Shippable dist directory (the theming decision frozen path). */
    private const DIST = __DIR__ . '/../../../resources/dist';

    /** Delivered extensions: CSS plus the brand logos the prototype-parity
     * standalone header renders (owner decision 2026-12-12). */
    private const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}\.(css|png)$/';

    /** Content types per extension — never a host-supplied value. */
    private const TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'png' => 'image/png',
    ];

    /**
     * Stream one whitelisted package stylesheet. Unknown or non-existent
     * names 404 (never a directory listing, never a fallback read).
     */
    public function css(string $file): Response
    {
        $root = realpath(self::DIST);
        $name = (string) $file;

        if ($root === false || preg_match(self::PATTERN, $name) !== 1) {
            throw new NotFoundHttpException();
        }

        $path = realpath($root . DIRECTORY_SEPARATOR . $name);

        if ($path === false || ! is_file($path) || ! str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
            throw new NotFoundHttpException();
        }

        $etag = md5($name . '|' . (string) (filesize($path) ?: 0) . '|' . (string) (filemtime($path) ?: 0));
        $type = self::TYPES[pathinfo($name, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return response((string) file_get_contents($path), 200, [
                'Content-Type' => $type,
                'X-Content-Type-Options' => 'nosniff',
                // The layouts stamp every asset URL with ?v=<mtime>, so one
                // URL always maps to one content version and may be cached
                // forever (immutable). Owner QA 2026-12-12: an UNversioned
                // URL with a year-long max-age pinned stale CSS in browsers
                // and made shipped fixes invisible; the version query is the
                // bust, the ETag stays as the revalidation fallback.
                'Cache-Control' => 'public, max-age=31536000, immutable',
            ])
            ->setEtag($etag);
    }
}
