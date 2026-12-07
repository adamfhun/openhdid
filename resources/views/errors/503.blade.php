{{--
    503: maintenance mode (php artisan down, the guided upgrade's quiet step: install.sh upgrade)
    says so in the visitor's language; any other 503 stays neutral. Plain, without the panel's
    assets: they may be the ones being replaced.
--}}
@php($upgrading = app()->isDownForMaintenance())
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $upgrading ? __('Upgrade in progress') : __('Service unavailable') }}</title>
</head>
<body>
<h1>{{ $upgrading ? __('Upgrade in progress') : __('Service unavailable') }}</h1>
<p>{{ $upgrading ? __('The system is being upgraded and will be back in a few minutes. Please try again later.') : __('The service is not available for a moment. Please try again later.') }}</p>
</body>
</html>
