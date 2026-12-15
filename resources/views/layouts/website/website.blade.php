<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $activeLanguage->direction ?? 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title>Website</title>
    @vite(['resources/sass/app.scss','resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body>
    {{ $slot }}
    @livewireScripts
    <x-device-fingerprint-script />
</body>
</html>