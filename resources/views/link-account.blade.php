{{-- Converse account link confirmation (Statamic Converse). Standalone page: Statamic 6 has no Blade CP layout. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect your {{ $platform }} account · {{ config('app.name') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 15px/1.5 ui-sans-serif, system-ui, sans-serif; background: Canvas; color: CanvasText; }
        main { max-width: 26rem; padding: 2rem; border: 1px solid color-mix(in srgb, CanvasText 15%, transparent); border-radius: 0.75rem; }
        h1 { margin: 0 0 0.75rem; font-size: 1.25rem; }
        p { margin: 0 0 1rem; color: color-mix(in srgb, CanvasText 75%, transparent); }
        button { font: inherit; font-weight: 600; padding: 0.5rem 1rem; border: 0; border-radius: 0.5rem; background: #4f46e5; color: white; cursor: pointer; }
        a { color: inherit; margin-left: 0.75rem; }
    </style>
</head>
<body>
    <main>
        <h1>Connect your {{ $platform }} account</h1>
        <p>
            {{ $chatName ? $chatName.' on '.$platform : 'Your '.$platform.' account' }} will act as
            <strong>{{ $userName }}</strong> when you chat with the assistant there, with your control panel permissions.
            Changes still need your approval in the chat.
        </p>
        <form method="POST" action="{{ $action }}">
            @csrf
            <button type="submit">Connect</button>
            <a href="{{ cp_route('index') }}">Cancel</a>
        </form>
    </main>
</body>
</html>
