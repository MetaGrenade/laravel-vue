{{--
    The standalone page for a status that has no view of its own: 4xx.blade.php and 5xx.blade.php are what Laravel looks for when there is
    no 410.blade.php, and both are this. Without them the answer is the framework's last resort ("Oops! An Error Occurred ... Something is
    broken"), unstyled, blaming the site and with no way back (docs/error-pages.md).
--}}
@extends('errors::minimal')

@php
    $status = $exception->getStatusCode();

    // The words an abort() was given are for people ("The downloads for this order have expired."). A message of the framework's own
    // (a method and a route for a 405, a host for a 400) is not, and no exception but a plain HttpException is one an abort() made.
    $said = get_class($exception) === \Symfony\Component\HttpKernel\Exception\HttpException::class ? trim($exception->getMessage()) : '';
@endphp

@section('title', \Symfony\Component\HttpFoundation\Response::$statusTexts[$status] ?? __('Error'))
@section('code', $status)
@section('message', $said)
