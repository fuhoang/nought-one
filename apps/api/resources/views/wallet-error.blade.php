<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Apple Wallet download | nought.one</title>
</head>
<body>
<main>
    <h1>Couldn’t download your Wallet pass</h1>
    @if ($status === 401 || $status === 419)
        <p>Your secure session has ended or changed. Sign in and try again.</p>
        <p><a href="{{ $frontend }}/login">Sign in to nought.one</a></p>
    @elseif ($status === 404)
        <p>Apple Wallet is unavailable or this card is no longer eligible.</p>
    @elseif ($status === 429)
        <p>Too many download attempts. Wait a minute, then try again.</p>
    @else
        <p>Apple Wallet is temporarily unavailable. Please try again later.</p>
    @endif
    <p><a href="{{ $frontend }}/dashboard">Back to your cards</a></p>
</main>
</body>
</html>
