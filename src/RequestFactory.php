<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer;

use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Volucer\Request as VolucerRequest;

/**
 * Translate one volucer request into a Laravel request.
 *
 * Laravel's request *is* a Symfony request with extra behaviour, so the translation has two
 * steps: build a Symfony request from the frame, then convert it with
 * `Illuminate\Http\Request::createFromBase()` — the same path `Request::capture()` takes under a
 * SAPI. Reimplementing that second step would be a second answer to a question Laravel already
 * answers, and the two would drift.
 *
 * ## What a worker does not have
 *
 * Under a SAPI Laravel reads the PHP superglobals. A worker has a method, a URI, headers and an
 * already-read body, so the three that must be reconstructed are the same three every bridge has:
 *
 * - **the body**, parsed for the media types PHP parses and no others;
 * - **the cookies**, parsed from the `Cookie` header, without which every session looks new and
 *   every request starts one;
 * - **`REMOTE_ADDR`**, without which `$request->ip()` is `null` and every rate limiter keys on the
 *   same nothing.
 */
final class RequestFactory
{
    /**
     * @param list<string>|null $trustedProxies CIDRs whose `X-Forwarded-For` is believed; null
     *                                          means "configure nothing", which is the safe default
     */
    public function create(VolucerRequest $request, ?array $trustedProxies = null): LaravelRequest
    {
        $base = $this->symfonyRequest($request);

        if ($trustedProxies !== null) {
            SymfonyRequest::setTrustedProxies($trustedProxies, SymfonyRequest::HEADER_X_FORWARDED_FOR);
        }

        /** @var LaravelRequest $laravel */
        $laravel = LaravelRequest::createFromBase($base);

        // `createFromBase()` copies `$request->content` and re-parses only JSON, because under a
        // SAPI `$_POST` is already populated by PHP. A worker has no `$_POST`, so a *form* body is
        // carried across explicitly — without this `$request->request` is empty and every
        // controller reads "the client sent nothing". The JSON case is left alone: Laravel has
        // already put the decoded object in `request`, and replacing it would undo that.
        $parsed = self::parsedBody($request);
        if ($parsed !== null) {
            $laravel->request->replace($parsed);
        }

        return $laravel;
    }

    /**
     * The Symfony request the conversion starts from.
     *
     * Public so a test can assert the intermediate value: the three fields that are easy to get
     * wrong are all decided here, and by the time `createFromBase()` has run they are one object
     * removed from the cause of the mistake.
     */
    public function symfonyRequest(VolucerRequest $request): SymfonyRequest
    {
        [$host, $port] = self::splitHost($request->header('Host'), $request->https);

        $server = [
            'REQUEST_METHOD' => $request->method,
            'REQUEST_URI' => $request->uri,
            'QUERY_STRING' => self::queryString($request->uri),
            'SERVER_PROTOCOL' => $request->protocol,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $port,
            'HTTP_HOST' => $request->header('Host') ?? $host,
            'REMOTE_ADDR' => $request->remoteAddr,
            'SCRIPT_NAME' => '',
            'SCRIPT_FILENAME' => $request->scriptFilename,
            'HTTPS' => $request->https ? 'on' : 'off',
        ];

        foreach ($request->headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', (string) $name));

            // `Host` is already `HTTP_HOST`, resolved once above. Adding it again produces
            // `example.test, example.test`, which Symfony refuses as a suspicious host — and
            // would be a wrong header even if it accepted it.
            if ($key === 'HOST') {
                continue;
            }

            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $server[$key] = (string) $value;
                continue;
            }

            $server['HTTP_' . $key] = isset($server['HTTP_' . $key])
                ? $server['HTTP_' . $key] . ', ' . $value
                : (string) $value;
        }

        $symfony = SymfonyRequest::create(
            $request->uri,
            $request->method,
            [],
            self::cookies($request->header('Cookie') ?? ''),
            self::uploadedFiles($request),
            $server,
            $request->body,
        );

        // `create()` does not parse a body, because under a SAPI PHP has already read it. A
        // worker's body is bytes on the wire, so the two media types Symfony itself parses are
        // parsed here — the same rule `createFromGlobals()` follows, reached from the other side.
        $parsed = self::parsedBody($request);
        if ($parsed !== null) {
            $symfony->request->replace($parsed);
        }

        return $symfony;
    }

    /**
     * The uploaded files, translated out of the SDK's `$_FILES` shape.
     *
     * `FileBag` already does the translation, and accepts a raw `$_FILES` array, so this is a
     * pass-through — but it is spelled out rather than inlined because the *shape* is the point:
     * `$_FILES` is transposed (`$_FILES['a']['name']['b']` for `a[b]`), `FileBag` understands
     * that, and hand-building `UploadedFile` objects here would mean re-deriving it wrongly.
     *
     * A `multipart/form-data` request now reaches this, which it did not before the SDK parsed
     * multipart itself.
     *
     * @return array<string, mixed>
     */
    private static function uploadedFiles(VolucerRequest $request): array
    {
        $files = $request->files();
        if ($files === []) {
            return [];
        }

        // **`test = true`, because this is not a SAPI upload.** `UploadedFile::isValid()` asks
        // `is_uploaded_file()` when `test` is false, and that returns false for any file a
        // worker wrote — so without this flag every upload would be "invalid" and `move()`
        // would throw. `test = true` is what Laravel's own `UploadedFile::fake()` and the
        // framework test client use for exactly this reason.
        //
        // The consequence is deliberate and documented: `isValid()` no longer proves the file
        // came from an upload. An application that relies on that as a security property must
        // call `Volucer\Uploads::move()`, which is the same in both modes.
        $converted = [];
        foreach ($files as $field => $entry) {
            $converted[$field] = self::asTestFile($entry);
        }

        return $converted;
    }

    /**
     * Mark every leaf of a `$_FILES` tree as a test file so it does not consult `is_uploaded_file()`.
     *
     * Two things have to be true, and missing either one is silent:
     *
     * 1. **The object is built with `test = true`.** `isValid()` calls `is_uploaded_file()`
     *    otherwise, and that returns false for any file a worker wrote.
     * 2. **The object is an `Illuminate\Http\UploadedFile`, not the Symfony base class.**
     *    `Illuminate\Http\Request::createFromBase()` calls
     *    `UploadedFile::createFromBase($file, $test = false)`, which *rebuilds* any file that is
     *    not already an instance of Laravel's class — and rebuilds it with `test = false`. A
     *    Symfony `UploadedFile` therefore loses the flag between here and the application, which
     *    is a failure that only shows up when something calls `isValid()` or `move()`.
     *
     * `FileBag` is happy with either class, which is why nothing complains on the way in.
     *
     * @param mixed $entry
     * @return mixed
     */
    private static function asTestFile($entry)
    {
        if (!is_array($entry)) {
            return $entry;
        }

        // A leaf has all six keys with scalar values; anything else is a nested group.
        if (isset($entry['tmp_name'], $entry['name'], $entry['error'], $entry['size'])
            && !is_array($entry['tmp_name'])) {
            /** @var string $tmp */
            $tmp = (string) $entry['tmp_name'];
            /** @var string $name */
            $name = (string) $entry['name'];
            /** @var string $type */
            $type = (string) ($entry['type'] ?? '');
            /** @var int $error */
            $error = (int) $entry['error'];

            return new UploadedFile($tmp, $name, $type, $error, true);
        }

        $out = [];
        foreach ($entry as $key => $value) {
            $out[$key] = self::asTestFile($value);
        }

        return $out;
    }

    /**
     * The parsed body, for the media types a PHP SAPI would populate `$_POST` from.
     *
     * Both are handled, by different routes: a urlencoded body is parsed here, while
     * `multipart/form-data` is taken from the SDK's already-parsed `post` array. Re-parsing the
     * raw body for multipart would be wrong twice over — the SDK streamed each file part to disk
     * as it arrived, and `$request->body` may be large.
     *
     * @return array<string, mixed>|null
     */
    public static function parsedBody(VolucerRequest $request): ?array
    {
        $contentType = strtolower(trim(explode(';', $request->contentType() ?? '')[0]));

        if ($contentType === 'multipart/form-data') {
            $post = $request->post();

            // `null` rather than `[]`: Symfony distinguishes "no parsed body" from "an empty one",
            // and a multipart form with no text fields is the former — its files arrive through
            // the `files` argument instead.
            return $post === [] ? null : $post;
        }

        if ($request->body === '') {
            return null;
        }

        if ($contentType !== 'application/x-www-form-urlencoded') {
            return null;
        }

        $parsed = [];
        // `parse_str` is what a SAPI uses, including its legacy key mangling, so a worker behaves
        // like the deployment the application was tested on rather than tidier than it.
        parse_str($request->body, $parsed);

        return $parsed;
    }

    /**
     * Parse a `Cookie` header the way PHP does.
     *
     * @return array<string, string>
     */
    public static function cookies(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }

            $at = strpos($pair, '=');
            if ($at === false) {
                continue;
            }

            $name = urldecode(substr($pair, 0, $at));
            if ($name === '') {
                continue;
            }

            $cookies[$name] = urldecode(substr($pair, $at + 1));
        }

        return $cookies;
    }

    /**
     * Split a `Host` header into a name and a port, handling a bracketed IPv6 literal.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitHost(?string $host, bool $https): array
    {
        $default = $https ? '443' : '80';

        if ($host === null || trim($host) === '') {
            return ['localhost', $default];
        }

        $host = trim($host);

        if (str_starts_with($host, '[')) {
            $closing = strpos($host, ']');
            if ($closing !== false) {
                $name = substr($host, 0, $closing + 1);
                $rest = substr($host, $closing + 1);

                return str_starts_with($rest, ':') && strlen($rest) > 1
                    ? [$name, substr($rest, 1)]
                    : [$name, $default];
            }

            return [$host, $default];
        }

        if (str_contains($host, ':')) {
            $at = strrpos($host, ':');
            $name = substr($host, 0, $at);
            $port = substr($host, $at + 1);
            if ($name !== '' && $port !== '') {
                return [$name, $port];
            }
        }

        return [$host, $default];
    }

    public static function queryString(string $uri): string
    {
        $at = strpos($uri, '?');

        return $at === false ? '' : substr($uri, $at + 1);
    }
}
