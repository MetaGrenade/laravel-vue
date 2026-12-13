<?php

namespace App\Support\Errors;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Words for a refusal that came with none (docs/api.md, "Errors").
 *
 * `abort(403)` and `abort(404)` carry no text, and Laravel answers a request for JSON with exactly that: `{"message":""}`. A client that
 * shows or logs the message of a refusal then shows or logs nothing, for the calls the site refuses on purpose (reporting your own
 * comment, a thread that is not published). A refusal with something to say, and every answer that is not a refusal, is left as it is.
 */
final class JsonErrorMessage
{
    public static function given(Response $response): Response
    {
        $status = $response->getStatusCode();

        if (! $response instanceof JsonResponse || $status < 400) {
            return $response;
        }

        $data = $response->getData(true);

        if (! is_array($data) || ($data['message'] ?? null) !== '') {
            return $response;
        }

        $data['message'] = in_array($status, ErrorPages::STATUSES, true)
            ? __("errors.actions.{$status}")
            : (Response::$statusTexts[$status] ?? 'Error');

        return $response->setData($data);
    }
}
