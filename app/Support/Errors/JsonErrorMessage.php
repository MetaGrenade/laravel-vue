<?php

namespace App\Support\Errors;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Words for a refusal that came with none (docs/api.md, "Errors").
 *
 * `abort(403)` and `abort(404)` carry no text, and Laravel answers a request for JSON with exactly that: `{"message":""}`. A client that
 * shows or logs the message of a refusal then shows or logs nothing, for the calls the site refuses on purpose (reporting your own
 * comment, a thread that is not published). A refusal with something to say, and every answer that is not a refusal, is left as it is.
 *
 * One exception: a record that is not there. Laravel's own words for it are `No query results for model [App\Models\Blog] nope`, which
 * names a class of this application and the value that was asked for, so the site's words are given instead.
 */
final class JsonErrorMessage
{
    public static function given(Response $response, ?Throwable $e = null): Response
    {
        $status = $response->getStatusCode();

        if (! $response instanceof JsonResponse || $status < 400) {
            return $response;
        }

        $data = $response->getData(true);

        if (! is_array($data)) {
            return $response;
        }

        // A route that binds a record (`/blogs/{blog}`) answers a miss with a 404 made from the ModelNotFoundException.
        $missing = $e instanceof NotFoundHttpException && $e->getPrevious() instanceof ModelNotFoundException;

        if (($data['message'] ?? null) !== '' && ! $missing) {
            return $response;
        }

        $data['message'] = in_array($status, ErrorPages::STATUSES, true)
            ? __("errors.actions.{$status}")
            : (Response::$statusTexts[$status] ?? 'Error');

        return $response->setData($data);
    }
}
