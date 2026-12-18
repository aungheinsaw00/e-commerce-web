<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>333 Car Spare Parts &amp; Accessories</title>

        <link rel="icon" type="image/png" href="{{ asset('images/333-logo.png') }}">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-blue-50">
            <div>
                <a href="/">
                    <x-application-logo class="mx-auto h-40 w-40" />
                    <p class="mt-3 text-center font-bold text-blue-800">333 Car Spare Parts &amp; Accessories</p>
                </a>
            </div>

            <div class="w-full sm:max-w-md mt-6 px-6 py-4 border border-blue-100 bg-white shadow-md overflow-hidden sm:rounded-2xl">
                {{ $slot }}
            </div>
        </div>
    </body>
</html>
