<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>500 — Server Error</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-gray-50 flex items-center justify-center p-4">
    <div class="text-center max-w-md">
        <p class="text-8xl font-black text-gray-200">500</p>
        <h1 class="mt-2 text-2xl font-bold text-gray-800">Server Error</h1>
        <p class="mt-2 text-gray-500">Something went wrong on our end. Please try again later.</p>
        @if ($requestId = request()?->attributes->get('request_id'))
            {{-- Matches Admin → Request Monitor, so a reported error can be found instantly --}}
            <p class="mt-3 text-xs text-gray-400">Reference: <span class="font-mono select-all">{{ $requestId }}</span></p>
        @endif
        <a href="/"
           class="mt-6 inline-flex items-center gap-2 rounded bg-gray-900 px-5 py-2 text-sm font-medium text-white hover:bg-gray-700 transition-colors">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12 11.204 3.045c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" />
            </svg>
            Go Home
        </a>
    </div>
</body>
</html>
