<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The error answer of the ISPmanager channel (`/dnsmgr`), the one place that knows its
 * shape. Used by the controller and by everything that can answer before or instead of it:
 * the firewall, the rate limiter and the exception handler.
 */
final class CompatErrorResponse
{
    /**
     * The format a request asks for with `out`, in the query or in the body.
     *
     * @return string `json`, or anything else for XML
     */
    public static function format(Request $request): string
    {
        // Not get(): it throws for an array, and the exception handler asks here too.
        $format = $request->query->all()['out'] ?? $request->request->all()['out'] ?? 'xml';

        return is_string($format) ? $format : 'xml';
    }

    /**
     * The error for a failure that no action worded itself, by its HTTP status.
     */
    public static function forStatus(int $httpStatus, string $message, string $format): Response
    {
        [$code, $type] = match (true) {
            $httpStatus === 401 => [1, 'auth'],
            $httpStatus === 403 => [2, 'access'],
            $httpStatus === 404 => [2, 'notfound'],
            $httpStatus === 409 => [2, 'exists'],
            $httpStatus < 500 => [4, 'value'],
            default => [5, 'internal'],
        };

        return self::create($code, $type, 'request', $message, $format, $httpStatus);
    }

    /**
     * Build the error in JSON or XML.
     *
     * @param int    $code   DNSmanager error code (1 access, 2 state, 4 value, 5 internal)
     * @param string $type   e.g. `auth`, `value`, `exists`, `internal`
     * @param string $object what the error is about, e.g. `domain`
     */
    public static function create(int $code, string $type, string $object, string $message, string $format, int $httpStatus): Response
    {
        if ($format === 'json') {
            return new Response(
                json_encode(
                    ['doc' => ['error' => ['code' => $code, 'type' => $type, 'object' => $object, 'message' => $message]]],
                    \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE
                ),
                $httpStatus,
                ['Content-Type' => 'application/json']
            );
        }

        return new Response(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<doc><error code="' . $code . '" type="' . htmlspecialchars($type, \ENT_XML1)
                . '" object="' . htmlspecialchars($object, \ENT_XML1) . '">'
                . '<msg>' . htmlspecialchars($message, \ENT_XML1) . '</msg></error></doc>',
            $httpStatus,
            ['Content-Type' => 'application/xml']
        );
    }
}
