<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal Links: href / src made absolute against the page URL, written as .NET's System.Uri writes them.
 *
 * Resolution follows RFC 3986 the way the Go port does it (net/url: Parse + ResolveReference), byte for byte.
 */
final class Links
{
    private const MODE_PATH = 0;
    private const MODE_HOST = 1;
    private const MODE_USER_PASSWORD = 2;
    private const MODE_FRAGMENT = 3;

    private const DEFAULT_PORTS = ['http' => '80', 'https' => '443', 'ftp' => '21', 'ws' => '80', 'wss' => '443'];
    private const RESERVED_FOR_DISPLAY = '%/?#[]@:!$&\'()*+,;=\\';
    private const UPPER_HEX = '0123456789ABCDEF';
    private const SLASH_SCHEMES = ['http' => true, 'https' => true, 'ftp' => true, 'ws' => true, 'wss' => true, 'file' => true];

    private function __construct()
    {
    }

    // ----- net/url escaping -----

    private static function shouldEscape(int $c, int $mode): bool
    {
        if (($c >= 0x61 && $c <= 0x7a) || ($c >= 0x41 && $c <= 0x5a) || ($c >= 0x30 && $c <= 0x39)) {
            return false;
        }
        $ch = chr($c);
        if ($mode === self::MODE_HOST && str_contains("!$&'()*+,;=:[]<>\"", $ch)) {
            return false;
        }
        switch ($ch) {
            case '-':
            case '_':
            case '.':
            case '~':
                return false;
            case '$':
            case '&':
            case '+':
            case ',':
            case '/':
            case ':':
            case ';':
            case '=':
            case '?':
            case '@':
                switch ($mode) {
                    case self::MODE_PATH:
                        return $ch === '?';
                    case self::MODE_USER_PASSWORD:
                        return $ch === '@' || $ch === '/' || $ch === '?' || $ch === ':';
                    case self::MODE_FRAGMENT:
                        return false;
                    default:
                        break;
                }
                break;
            default:
                break;
        }
        if ($mode === self::MODE_FRAGMENT && ($ch === '!' || $ch === '(' || $ch === ')' || $ch === '*')) {
            return false;
        }
        return true;
    }

    private static function unhex(string $c): int
    {
        return (int) hexdec($c);
    }

    /** @throws \UnexpectedValueException on a malformed URL */
    private static function unescape(string $s, int $mode): string
    {
        $count = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            $c = $s[$i];
            if ($c === '%') {
                $count++;
                if ($i + 2 >= $n || !ctype_xdigit($s[$i + 1]) || !ctype_xdigit($s[$i + 2])) {
                    throw new \UnexpectedValueException('invalid URL escape');
                }
                // in the host, %-encoding is only for non-ASCII bytes (and %25)
                if ($mode === self::MODE_HOST && self::unhex($s[$i + 1]) < 8 && substr($s, $i, 3) !== '%25') {
                    throw new \UnexpectedValueException('invalid URL escape');
                }
                $i += 3;
            } else {
                if ($mode === self::MODE_HOST && ord($c) < 0x80 && self::shouldEscape(ord($c), $mode)) {
                    throw new \UnexpectedValueException('invalid character in host name');
                }
                $i++;
            }
        }
        if ($count === 0) {
            return $s;
        }
        return rawurldecode($s);
    }

    private static function escape(string $s, int $mode): string
    {
        $out = '';
        $from = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = ord($s[$i]);
            if (self::shouldEscape($c, $mode)) {
                $out .= substr($s, $from, $i - $from) . '%' . self::UPPER_HEX[$c >> 4] . self::UPPER_HEX[$c & 15];
                $from = $i + 1;
            }
        }
        return $from === 0 ? $s : $out . substr($s, $from);
    }

    private static function validEncoded(string $s, int $mode): bool
    {
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $ch = $s[$i];
            if (str_contains("!$&'()*+,;=:@[]%", $ch)) {
                continue;
            }
            if (self::shouldEscape(ord($ch), $mode)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The part as written, with a percent-escape for each byte that cannot stand there as it is: what System.Uri
     * writes where net/url would escape the whole part anew. The chars of the part (a space excepted) and its escapes
     * stay as written: "(" is not made "%28", "%2F" is not made "/"; a control char stays as it is.
     */
    private static function escapeInvalid(string $s, int $mode): string
    {
        $out = '';
        $from = 0;
        $n = strlen($s);
        // a '#' in the fragment stays as it is, unless the fragment has an escape that System.Uri keeps
        $hash = $mode === self::MODE_FRAGMENT && !self::hasKeptEscape($s);
        for ($i = 0; $i < $n; $i++) {
            $c = ord($s[$i]);
            if ($c < 0x20 || $c === 0x7f || str_contains("!$&'()*+,;=:@[]%\\", $s[$i]) || !self::shouldEscape($c, $mode)
                || ($c === 0x23 && $hash)) {
                continue;
            }
            $out .= substr($s, $from, $i - $from) . '%' . self::UPPER_HEX[$c >> 4] . self::UPPER_HEX[$c & 15];
            $from = $i + 1;
        }
        return $from === 0 ? $s : $out . substr($s, $from);
    }

    /**
     * Whether the text has a percent-escape that System.Uri does not decode when it reads an address: one of a char
     * that is not unreserved (%20, %2F, %25...), or of bytes that are not a char an IRI may hold (%FF).
     */
    private static function hasKeptEscape(string $s): bool
    {
        $n = strlen($s);
        for ($i = strpos($s, '%'); $i !== false && $i < $n; $i = strpos($s, '%', $i)) {
            if ($i + 2 >= $n || !ctype_xdigit($s[$i + 1]) || !ctype_xdigit($s[$i + 2])) {
                return true;
            }
            $c = self::unhex(substr($s, $i + 1, 2));
            if ($c < 0x80) {
                if (!ctype_alnum(chr($c)) && !str_contains('-._~', chr($c))) {
                    return true;
                }
                $i += 3;
                continue;
            }
            $j = $i;
            $run = '';
            while ($j + 2 < $n && $s[$j] === '%' && ctype_xdigit($s[$j + 1]) && ctype_xdigit($s[$j + 2]) && ($v = self::unhex(substr($s, $j + 1, 2))) >= 0x80) {
                $run .= chr($v);
                $j += 3;
            }
            if (str_contains(self::iriChars($run, substr($s, $i, $j - $i), false), '%')) {
                return true;
            }
            $i = $j;
        }
        return false;
    }

    // ----- parsing -----

    /** @return array{string, string} the scheme and the rest */
    private static function getScheme(string $raw): array
    {
        $n = strlen($raw);
        for ($i = 0; $i < $n; $i++) {
            $c = $raw[$i];
            if (ctype_alpha($c)) {
                continue;
            }
            if (ctype_digit($c) || $c === '+' || $c === '-' || $c === '.') {
                if ($i === 0) {
                    return ['', $raw];
                }
                continue;
            }
            if ($c === ':') {
                if ($i === 0) {
                    throw new \UnexpectedValueException('missing protocol scheme');
                }
                return [substr($raw, 0, $i), substr($raw, $i + 1)];
            }
            return ['', $raw];
        }
        return ['', $raw];
    }

    private static function setPath(Url $u, string $p): void
    {
        $u->path = self::unescape($p, self::MODE_PATH);
        $u->rawPath = self::escape($u->path, self::MODE_PATH) === $p ? '' : $p;
    }

    private static function escapedPath(Url $u): string
    {
        if ($u->rawPath !== '') {
            try {
                if (self::unescape($u->rawPath, self::MODE_PATH) === $u->path) {
                    return self::validEncoded($u->rawPath, self::MODE_PATH)
                        ? $u->rawPath : self::escapeInvalid($u->rawPath, self::MODE_PATH);
                }
            } catch (\UnexpectedValueException) {
                // fall through
            }
        }
        if ($u->path === '*') {
            return '*';
        }
        return self::escape($u->path, self::MODE_PATH);
    }

    private static function escapedFragment(Url $u): string
    {
        if ($u->rawFragment !== '') {
            try {
                if (self::unescape($u->rawFragment, self::MODE_FRAGMENT) === $u->fragment) {
                    return self::validEncoded($u->rawFragment, self::MODE_FRAGMENT)
                        ? $u->rawFragment : self::escapeInvalid($u->rawFragment, self::MODE_FRAGMENT);
                }
            } catch (\UnexpectedValueException) {
                // fall through
            }
        }
        return self::escape($u->fragment, self::MODE_FRAGMENT);
    }

    private static function validOptionalPort(string $port): bool
    {
        if ($port === '') {
            return true;
        }
        if ($port[0] !== ':') {
            return false;
        }
        return strspn($port, '0123456789', 1) === strlen($port) - 1;
    }

    private static function parseHost(string $host): string
    {
        if (str_starts_with($host, '[')) {
            $i = strrpos($host, ']');
            if ($i === false) {
                throw new \UnexpectedValueException("missing ']' in host");
            }
            if (!self::validOptionalPort(substr($host, $i + 1))) {
                throw new \UnexpectedValueException('invalid port');
            }
        } else {
            $i = strrpos($host, ':');
            if ($i !== false && !self::validOptionalPort(substr($host, $i))) {
                throw new \UnexpectedValueException('invalid port');
            }
        }
        return self::unescape($host, self::MODE_HOST);
    }

    private static function validUserinfo(string $s): bool
    {
        return strspn($s, "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._:~!$&'()*+,;=%@") === strlen($s);
    }

    private static function parseAuthority(Url $u, string $authority): void
    {
        $i = strrpos($authority, '@');
        $u->host = self::parseHost($i === false ? $authority : substr($authority, $i + 1));
        if ($i === false) {
            return;
        }
        $userinfo = substr($authority, 0, $i);
        if (!self::validUserinfo($userinfo)) {
            throw new \UnexpectedValueException('invalid userinfo');
        }
        $colon = strpos($userinfo, ':');
        if ($colon === false) {
            $u->user = self::escape(self::unescape($userinfo, self::MODE_USER_PASSWORD), self::MODE_USER_PASSWORD);
        } else {
            $name = self::unescape(substr($userinfo, 0, $colon), self::MODE_USER_PASSWORD);
            $password = self::unescape(substr($userinfo, $colon + 1), self::MODE_USER_PASSWORD);
            $u->user = self::escape($name, self::MODE_USER_PASSWORD) . ':' . self::escape($password, self::MODE_USER_PASSWORD);
        }
    }

    /** net/url Parse. */
    private static function parseUrl(string $rawUrl, bool $allowControl = false): Url
    {
        $hash = strpos($rawUrl, '#');
        $u = self::parseNoFragment($hash === false ? $rawUrl : substr($rawUrl, 0, $hash), $allowControl);
        if ($hash !== false) {
            $frag = substr($rawUrl, $hash + 1);
            $u->fragment = self::unescape($frag, self::MODE_FRAGMENT);
            $u->rawFragment = self::escape($u->fragment, self::MODE_FRAGMENT) === $frag ? '' : $frag;
            $u->forceFragment = $frag === '';
        }
        return $u;
    }

    private static function parseNoFragment(string $raw, bool $allowControl): Url
    {
        if (!$allowControl && preg_match('/[\x00-\x1f\x7f]/', $raw)) {
            throw new \UnexpectedValueException('invalid control character in URL');
        }
        $u = new Url();
        if ($raw === '*') {
            $u->path = '*';
            return $u;
        }
        [$scheme, $rest] = self::getScheme($raw);
        $u->scheme = Chars::asciiLower($scheme);

        $q = strpos($rest, '?');
        if ($q !== false && $q === strlen($rest) - 1) {
            $u->forceQuery = true;
            $rest = substr($rest, 0, -1);
        } elseif ($q !== false) {
            $u->rawQuery = substr($rest, $q + 1);
            $rest = substr($rest, 0, $q);
        }

        if (!str_starts_with($rest, '/')) {
            if ($u->scheme !== '') {
                // rootless paths are opaque (RFC 3986)
                $u->opaque = $rest;
                return $u;
            }
            // a relative-path reference: the first segment cannot contain ':'
            $slash = strpos($rest, '/');
            if (str_contains($slash === false ? $rest : substr($rest, 0, $slash), ':')) {
                throw new \UnexpectedValueException('first path segment in URL cannot contain colon');
            }
        }

        if (($u->scheme !== '' || !str_starts_with($rest, '///')) && str_starts_with($rest, '//')) {
            $authority = substr($rest, 2);
            $rest = '';
            $slash = strpos($authority, '/');
            if ($slash !== false) {
                $rest = substr($authority, $slash);
                $authority = substr($authority, 0, $slash);
            }
            self::parseAuthority($u, $authority);
        }
        self::setPath($u, $rest);
        return $u;
    }

    private static function resolvePath(string $base, string $ref): string
    {
        if ($ref === '') {
            $full = $base;
        } elseif ($ref[0] !== '/') {
            $slash = strrpos($base, '/');
            $full = ($slash === false ? '' : substr($base, 0, $slash + 1)) . $ref;
        } else {
            $full = $ref;
        }
        if ($full === '') {
            return '';
        }

        $dst = '/';
        $first = true;
        $remaining = $full;
        $found = true;
        $elem = '';
        while ($found) {
            $slash = strpos($remaining, '/');
            $found = $slash !== false;
            $elem = $found ? substr($remaining, 0, $slash) : $remaining;
            $remaining = $found ? substr($remaining, $slash + 1) : '';
            if ($elem === '.') {
                $first = false;
                continue;
            }
            if ($elem === '..') {
                $str = substr($dst, 1);
                $index = strrpos($str, '/');
                $dst = '/';
                if ($index === false) {
                    $first = true;
                } else {
                    $dst .= substr($str, 0, $index);
                }
            } else {
                if (!$first) {
                    $dst .= '/';
                }
                $dst .= $elem;
                $first = false;
            }
        }
        if ($elem === '.' || $elem === '..') {
            $dst .= '/';
        }
        if (strlen($dst) > 1 && $dst[1] === '/') {
            $dst = substr($dst, 1);
        }
        return $dst;
    }

    /** net/url ResolveReference. */
    private static function resolveReference(Url $base, Url $ref): Url
    {
        $url = clone $ref;
        if ($ref->scheme === '') {
            $url->scheme = $base->scheme;
        }
        if ($ref->scheme !== '' || $ref->host !== '' || $ref->user !== null) {
            self::setPath($url, self::resolvePath(self::escapedPath($ref), ''));
            return $url;
        }
        if ($ref->opaque !== '') {
            $url->user = null;
            $url->host = '';
            $url->path = '';
            return $url;
        }
        if ($ref->path === '' && !$ref->forceQuery && $ref->rawQuery === '') {
            $url->rawQuery = $base->rawQuery;
            if ($ref->fragment === '' && !$ref->forceFragment) {
                $url->fragment = $base->fragment;
                $url->rawFragment = $base->rawFragment;
            }
        }
        if ($ref->path === '' && $base->opaque !== '') {
            $url->opaque = $base->opaque;
            $url->user = null;
            $url->host = '';
            $url->path = '';
            return $url;
        }
        $url->host = $base->host;
        $url->user = $base->user;
        self::setPath($url, self::resolvePath(self::escapedPath($base), self::escapedPath($ref)));
        return $url;
    }

    /** @return array{string, string} the host and the port */
    private static function splitHostPort(string $hostPort): array
    {
        $host = $hostPort;
        $port = '';
        $colon = strrpos($host, ':');
        if ($colon !== false && self::validOptionalPort(substr($host, $colon))) {
            $port = substr($host, $colon + 1);
            $host = substr($host, 0, $colon);
        }
        if (strlen($host) >= 2 && $host[0] === '[' && $host[-1] === ']') {
            $host = substr($host, 1, -1);
        }
        return [$host, $port];
    }

    /**
     * Decodes %XX escapes except those of reserved and control characters; escaped bytes of non-ASCII text are
     * decoded when they form valid UTF-8.
     */
    private static function unescapeForDisplay(string $s, bool $query = false): string
    {
        if (!str_contains($s, '%')) {
            return $s;
        }
        $out = '';
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            if ($s[$i] !== '%' || $i + 2 >= $n || !ctype_xdigit($s[$i + 1]) || !ctype_xdigit($s[$i + 2])) {
                $out .= $s[$i++];
                continue;
            }
            $c = self::unhex(substr($s, $i + 1, 2));
            if ($c < 0x80) {
                if ($c < 0x20 || $c === 0x7f || str_contains(self::RESERVED_FOR_DISPLAY, chr($c))) {
                    $out .= substr($s, $i, 3);
                } else {
                    $out .= chr($c);
                }
                $i += 3;
                continue;
            }
            // a run of escaped bytes >= 0x80: each char of valid UTF-8 that an IRI may hold is decoded
            $j = $i;
            $run = '';
            while ($j + 2 < $n && $s[$j] === '%' && ctype_xdigit($s[$j + 1]) && ctype_xdigit($s[$j + 2])) {
                $v = self::unhex(substr($s, $j + 1, 2));
                if ($v < 0x80) {
                    break;
                }
                $run .= chr($v);
                $j += 3;
            }
            $out .= self::iriChars($run, substr($s, $i, $j - $i), $query);
            $i = $j;
        }
        return $out;
    }

    /**
     * The bytes of $run (each one written as %XX in $escaped) with the chars an IRI may hold as they are and the
     * others escaped, as System.Uri writes them: U+00A0–U+D7FF, U+F900–U+FDCF, U+FDF0–U+FFEF and the planes 1–13
     * without their last two code points; private use (U+E000–U+F8FF and the planes 15, 16) only in the query.
     * U+FFFD, U+0080–U+009F and invalid UTF-8 stay escaped.
     */
    private static function iriChars(string $run, string $escaped, bool $query): string
    {
        $out = '';
        $n = strlen($run);
        for ($k = 0; $k < $n;) {
            $length = preg_match('/\G(?:[\xc2-\xdf][\x80-\xbf]|\xe0[\xa0-\xbf][\x80-\xbf]|[\xe1-\xec\xee\xef][\x80-\xbf]{2}'
                . '|\xed[\x80-\x9f][\x80-\xbf]|\xf0[\x90-\xbf][\x80-\xbf]{2}|[\xf1-\xf3][\x80-\xbf]{3}|\xf4[\x80-\x8f][\x80-\xbf]{2})/',
                $run, $m, 0, $k) === 1 ? strlen($m[0]) : 0;
            if ($length > 0 && self::iriAllowed(Chars::codePoint($m[0]), $query)) {
                $out .= $m[0];
            } else {
                $length = max($length, 1);
                $out .= substr($escaped, $k * 3, $length * 3);
            }
            $k += $length;
        }
        return $out;
    }

    private static function iriAllowed(int $cp, bool $query): bool
    {
        if ($cp < 0x10000) {
            return ($cp >= 0xA0 && $cp <= 0xD7FF) || ($cp >= 0xF900 && $cp <= 0xFDCF) || ($cp >= 0xFDF0 && $cp <= 0xFFEF)
                || ($query && $cp >= 0xE000 && $cp <= 0xF8FF);
        }
        if (($cp & 0xFFFF) > 0xFFFD) {
            return false;
        }
        return $cp < 0xE0000 || ($cp >= 0xE1000 && $cp < 0xF0000) || ($query && $cp >= 0xF0000);
    }

    /** The raw query with each non-ASCII char an IRI may not hold escaped (see iriChars). */
    private static function displayQuery(string $query): string
    {
        if (preg_match('/[\x80-\xff]/', $query) !== 1) {
            return self::unescapeForDisplay($query, true);
        }
        $escaped = preg_replace_callback('/[\x80-\xff]+/', static function (array $m): string {
            $hex = '';
            foreach (str_split($m[0]) as $byte) {
                $hex .= '%' . strtoupper(bin2hex($byte));
            }
            return $hex;
        }, $query);
        return self::unescapeForDisplay($escaped, true);
    }

    /**
     * Writes a resolved URL as the .NET version does (System.Uri.ToString): the scheme and host in lower case,
     * no default port, an empty path as "/", and percent-escapes decoded except those of the characters that delimit
     * URL parts ("%2F" stays) and of control characters; non-ASCII text is written as is.
     */
    private static function displayString(Url $u): string
    {
        $b = Chars::asciiLower($u->scheme) . ':';
        if ($u->opaque !== '') {
            $b .= $u->opaque;
        } else {
            if ($u->host !== '' || $u->user !== null) {
                $b .= '//';
                if ($u->user !== null) {
                    $b .= $u->user . '@';
                }
                [$host, $port] = self::splitHostPort($u->host);
                $b .= str_contains($host, ':') ? '[' . Chars::asciiLower($host) . ']' : Chars::lower(Chars::scrub($host));
                if ($port !== '' && $port !== (self::DEFAULT_PORTS[Chars::asciiLower($u->scheme)] ?? null)) {
                    $b .= ':' . $port;
                }
            }
            $path = self::escapedPath($u);
            if ($path === '' && $u->host !== '') {
                $path = '/';
            }
            $b .= self::unescapeForDisplay($path);
        }
        if ($u->rawQuery !== '' || $u->forceQuery) {
            $b .= '?' . self::displayQuery($u->rawQuery);
        }
        if ($u->fragment !== '' || $u->forceFragment) {
            $b .= '#' . self::unescapeForDisplay(self::escapedFragment($u));
        }
        return Chars::scrub($b);
    }

    /** Parses a page URL with its own scheme and host; null for anything else. */
    public static function absoluteUrl(string $s): ?Url
    {
        if ($s === '') {
            return null;
        }
        try {
            $u = self::parseUrl($s);
            if ($u->scheme === '' || ($u->host === '' && $u->opaque === '' && strcasecmp($u->scheme, 'file') !== 0)) {
                return null;
            }
            return $u;
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /** A link with its own scheme ("https://…", "mailto:…", "file:…"). "/path" and "//host/path" are relative. */
    private static function isAbsoluteLink(string $link): bool
    {
        try {
            return self::parseUrl(Chars::trimSpace($link))->scheme !== '';
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /**
     * The raw attribute value with its character references decoded and made absolute against the page.
     * Percent-escapes are part of the URL and are kept. An empty link gives the page URL.
     */
    public static function correctLink(string $raw, string $pageUrl, ?Url $base): string
    {
        if ($raw === '') {
            return $pageUrl;
        }
        $link = strpbrk($raw, "&\r") === false ? $raw : Decode::decode($raw, true);
        if ($base === null || self::isAbsoluteLink($link)) {
            return $link;
        }
        try {
            return self::displayString(self::resolveReference($base, self::parseReference(Chars::trimSpace($link))));
        } catch (\UnexpectedValueException) {
            return $link;
        }
    }

    /**
     * A link without a scheme, already decoded, made absolute against the page as System.Uri combines them; null when
     * it cannot be.
     */
    public static function resolveRelative(string $link, Url $base): ?string
    {
        // System.Uri escapes a '%' that starts no escape, and reads '\' as '/' in the path of http, https, ftp, ws, file
        if (str_contains($link, '%')) {
            $link = preg_replace('/%(?![0-9A-Fa-f]{2})/', '%25', $link);
        }
        if (str_contains($link, '\\') && isset(self::SLASH_SCHEMES[$base->scheme])) {
            $end = strcspn($link, '?#');
            $slashes = strtr(substr($link, 0, $end), '\\', '/') . substr($link, $end);
            // "/\x" is the path "//x", not the host x
            $link = str_starts_with($slashes, '//') && !str_starts_with($link, '//') ? '/.' . $slashes : $slashes;
        }
        // an escaped dot is a dot: "%2e%2e/" goes up a level
        if (stripos($link, '%2e') !== false) {
            $end = strcspn($link, '?#');
            $link = str_ireplace('%2e', '.', substr($link, 0, $end)) . substr($link, $end);
        }
        try {
            return self::displayString(self::resolveReference($base, self::parseReference(Chars::trimSpace($link))));
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * An address made absolute against the page as Uri.TryCreate(baseUri, url) does it when Uri.TryCreate(url,
     * UriKind.Absolute) does not give an address that is not a file (the way JSON-LD resolves them): the address as it
     * is when it has its own scheme or cannot be made absolute. A UNC path ("\\host\share") and a DOS path ("C:\x") are
     * file addresses; "https:x", without "//", is relative when the page has that scheme.
     */
    public static function resolveString(string $url, Url $base): string
    {
        $link = Chars::trimSpace($url);
        if (str_starts_with($link, '\\\\')) {
            $path = ltrim(strtr(substr($link, 2), '\\', '/'), '/');
            return 'file://' . (str_contains($path, '/') ? $path : $path . '/');
        }
        try {
            [$scheme, $rest] = self::getScheme($link);
        } catch (\UnexpectedValueException) {
            $scheme = ''; // ":x"
        }
        if (strlen($scheme) === 1 && $rest === '') {
            $link = './' . $link; // "x:" is a relative path
        } elseif ($scheme !== '') {
            $lower = Chars::asciiLower($scheme);
            if (strlen($scheme) === 1 && ctype_alpha($scheme) && $rest !== '' && ($rest[0] === '/' || $rest[0] === '\\')) {
                return 'file:///' . $scheme . ':' . strtr($rest, '\\', '/');
            }
            // "https://x" and "https:\\x" are addresses of their own, written as they are
            if ($lower === 'file' || !isset(self::SLASH_SCHEMES[$lower]) || strtr(substr($rest, 0, 2), '\\', '/') === '//'
                || $lower !== $base->scheme) {
                return $url;
            }
            if ($rest === '') {
                return self::displayString($base); // "https:" on an https page: the page itself
            }
            // "https:x" on an https page; "https: /x" is the path " /x"
            $link = str_contains('/?#', $rest[0]) ? $rest : './' . $rest;
        }
        // "//host/path": System.Uri wants a host it can read ("//", "//#x", "//*p" are not made absolute)
        if (str_starts_with($link, '//') && preg_match('~^//(?:[^/?#@]*@)?(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9_%\x80-\xff-]+(?:\.[A-Za-z0-9_%\x80-\xff-]+)*\.?)(?::[0-9]*)?(?:[/?#]|$)~', $link) !== 1) {
            return $url;
        }
        return self::resolveRelative($link, $base) ?? $url;
    }

    /**
     * A link to resolve against the page. System.Uri reads a link without a scheme as a path relative to the page also
     * where net/url refuses it: with a control char in it (kept as it is) or with ':' in its first segment
     * ("java script:x", ":x"; RFC 3986 writes such a path as "./java script:x").
     */
    private static function parseReference(string $link): Url
    {
        try {
            return self::parseUrl($link);
        } catch (\UnexpectedValueException $e) {
            try {
                if (self::getScheme($link)[0] !== '') {
                    throw $e;
                }
            } catch (\UnexpectedValueException) {
                // ":x": no scheme either
            }
            if ($link !== '' && $link[0] !== '/' && $link[0] !== '?' && $link[0] !== '#') {
                $link = './' . $link;
            }
            return self::parseUrl($link, true);
        }
    }

    /** Everything after the first ':' of a link with the scheme (mailto, tel), or "". */
    public static function afterScheme(string $rawHref, string $scheme): string
    {
        $href = Chars::trimSpace(Decode::decode($rawHref, true));
        if (strlen($href) < strlen($scheme) || strncasecmp($href, $scheme, strlen($scheme)) !== 0) {
            return '';
        }
        $i = strpos($href, ':');
        return $i === false ? '' : substr($href, $i + 1);
    }
}
