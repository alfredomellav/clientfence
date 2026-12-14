<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Http;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final readonly class ResponseFactory
{
    public function normalize(mixed $result): Response
    {
        if ($result instanceof Response) {
            return $result;
        }

        return new Response((string) ($result ?? ''));
    }

    public function html(string $content, int $statusCode = Response::HTTP_OK, array $headers = []): Response
    {
        $response = new Response($content, $statusCode);
        $response->headers->add($headers);

        return $response;
    }

    public function error(string $content, \Exception $exception, ?int $statusCode = null, array $headers = []): Response
    {
        $exceptionCode = $exception->getCode();
        $statusCode ??= $exceptionCode >= 100 && $exceptionCode < 600 ? $exceptionCode : Response::HTTP_INTERNAL_SERVER_ERROR;

        return $this->html($content, $statusCode, $headers);
    }

    public function redirect(string $location, int $statusCode = Response::HTTP_FOUND): RedirectResponse
    {
        return new RedirectResponse($location, $statusCode);
    }

    /**
     * ClientFence: a redirect the browser makes from this site's own page, for a return from a payment page on another
     * site. A 302 from there is still a cross-site navigation, so the browser leaves out the SameSite=Strict session
     * cookie and the client lands on the sign-in page; a navigation this page starts is same-site and keeps it.
     */
    public function sameSiteRedirect(string $location): Response
    {
        $url = htmlspecialchars($location, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $response = new Response('<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta http-equiv="refresh" content="0;url=' . $url . '"><title>…</title></head>'
            . '<body><p><a href="' . $url . '">' . $url . '</a></p></body></html>');
        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function file(string $filename, string $contentType, mixed $path): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $contentType);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $filename);

        return $response;
    }

    public function download(string $filename, mixed $path): BinaryFileResponse
    {
        $response = $this->file($filename, 'application/octet-stream', $path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Description', 'File Transfer');

        return $response;
    }
}
