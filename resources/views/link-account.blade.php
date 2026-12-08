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
        main { max-width: 28rem; padding: 2rem; border: 1px solid color-mix(in srgb, CanvasText 15%, transparent); border-radius: 0.75rem; }
        h1 { margin: 0 0 0.75rem; font-size: 1.25rem; }
        p { margin: 0 0 1rem; color: color-mix(in srgb, CanvasText 75%, transparent); }
        dl { display: grid; grid-template-columns: auto 1fr; gap: 0.25rem 0.75rem; margin: 0 0 1rem; padding: 0.75rem 1rem; border-radius: 0.5rem; background: color-mix(in srgb, CanvasText 5%, transparent); }
        dt { color: color-mix(in srgb, CanvasText 60%, transparent); }
        dd { margin: 0; overflow-wrap: anywhere; }
        .warning { padding: 0.75rem 1rem; border-radius: 0.5rem; border: 1px solid #d97706; background: color-mix(in srgb, #f59e0b 12%, transparent); color: CanvasText; }
        button { font: inherit; font-weight: 600; padding: 0.5rem 1rem; border: 0; border-radius: 0.5rem; background: #4f46e5; color: white; cursor: pointer; }
        a { color: inherit; margin-left: 0.75rem; }
    </style>
</head>
<body>
    <main>
        <h1>Connect your {{ $platform }} account</h1>

        <p class="warning">
            <strong>Only continue if you opened this link from your own direct message with the bot.</strong>
            If someone sent it to you, close this page.
        </p>

        <p>This chat account will act as <strong>{{ $userName }}</strong>@if ($userEmail && $userEmail !== $userName) ({{ $userEmail }})@endif when you chat with the assistant there, with your control panel permissions. Changes still need your approval in the chat.</p>

        <dl>
            <dt>Platform</dt>
            <dd>{{ $platform }}@if (strcasecmp($connection, $platform) !== 0) ({{ $connection }})@endif</dd>
            @if ($chatUsername)
                <dt>Username</dt>
                <dd>{{ '@'.$chatUsername }}</dd>
            @endif
            @if ($chatName)
                <dt>Display name</dt>
                <dd>{{ $chatName }}</dd>
            @endif
            <dt>Account id</dt>
            <dd><code>{{ $chatId }}</code></dd>
            <dt>Requested in</dt>
            <dd>{{ $fromDirectMessage ? 'A direct message with the bot' : 'A channel or group, not a direct message' }}</dd>
        </dl>

        <p>Anyone can copy a display name. Check the username and account id against your own {{ $platform }} profile.</p>

        <form method="POST" action="{{ $action }}">
            @csrf
            <button type="submit">Connect</button>
            <a href="{{ cp_route('index') }}">Cancel</a>
        </form>
    </main>
</body>
</html>
