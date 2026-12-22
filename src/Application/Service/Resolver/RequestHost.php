<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service\Resolver;

use Semitexa\Core\Request;

/**
 * The host a request came to, lowercase and without its port: the form hosts are compared in.
 * `site.test.` is `site.test`: the dot only says the name is complete.
 */
final class RequestHost
{
    public static function of(Request $request): ?string
    {
        // Under Swoole the host is a header; hand-built requests (CLI, tests) set a server value.
        foreach (['HTTP_HOST', 'SERVER_NAME', 'host', 'server_name'] as $key) {
            $host = $request->getServer($key);
            if ($host !== '') {
                return self::normalize($host);
            }
        }

        return self::normalize((string) ($request->getHeader('host') ?? ''));
    }

    public static function normalize(string $host): ?string
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            return null;
        }

        if ($host[0] === '[') {
            $endBracketPos = strpos($host, ']');

            if ($endBracketPos === false) {
                return null;
            }

            $host = substr($host, 0, $endBracketPos + 1);
        } else {
            $host = rtrim(explode(':', $host, 2)[0], '.');
        }

        return $host === '' ? null : $host;
    }
}
