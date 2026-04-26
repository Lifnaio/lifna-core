<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Terms of Service — Lifna</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=typography"></script>
    <style>body{font-family:'Inter',sans-serif;}</style>
</head>
<body class="bg-gray-50">
<div class="max-w-3xl mx-auto px-6 py-16">
    <a href="{{ route('welcome') }}" class="text-sm text-purple-600 hover:underline">← Back to Lifna</a>
    <div class="mt-8 bg-white rounded-xl border border-gray-200 p-8 prose prose-gray max-w-none">
        <h1>Terms of Service</h1>
        <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-4 not-prose mb-6">
            <p class="text-sm text-yellow-800"><strong>Legal notice:</strong> Placeholder document. Requires review by qualified legal counsel before production use.</p>
        </div>
        <p>Last updated: {{ now()->format('d F Y') }} — Placeholder version</p>
        <h2>Service description</h2>
        <p>Lifna provides Drupal CMS hosting services. [Full terms to be completed by legal counsel]</p>
        <h2>Acceptable use</h2>
        <p>[Placeholder — to be completed by legal counsel]</p>
        <h2>Billing</h2>
        <p>The base price is £25/month per live site. Billing activates when a custom domain is added. [Full billing terms to be added]</p>
        <h2>Data and privacy</h2>
        <p>See our <a href="{{ route('privacy') }}">Privacy Policy</a> and <a href="{{ route('dpa') }}">Data Processing Agreement</a>.</p>
    </div>
</div>
</body>
</html>
