<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title') · Mail outbox</title>
<style>
    body { margin: 0; padding: 24px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 14px; color: #e5e7eb; background: #1a1a1a; color-scheme: dark; }
    main { max-width: 1100px; margin: 0 auto; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 16px; margin: 28px 0 8px; }
    .hint { color: #9ca3af; margin: 0 0 16px; }
    .badge { display: inline-block; padding: 1px 6px; border-radius: 4px; background: #422006; color: #fcd34d; font-size: 12px; }
    .badge-bad { background: #450a0a; color: #fca5a5; }
    table { width: 100%; border-collapse: collapse; background: #262626; border: 1px solid #3f3f46; }
    th, td { text-align: left; padding: 6px 10px; border-bottom: 1px solid #3f3f46; vertical-align: top; }
    th { background: #303030; font-weight: 600; }
    a { color: #60a5fa; }
    pre { margin: 0; padding: 12px; background: #262626; border: 1px solid #3f3f46; white-space: pre-wrap; word-break: break-word; font-family: Menlo, Consolas, monospace; font-size: 12px; }
    dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0 0 16px; padding: 12px; background: #262626; border: 1px solid #3f3f46; }
    dt { font-weight: 600; color: #d1d5db; }
    dd { margin: 0; }
    .tabs input { position: absolute; opacity: 0; }
    .tabs label { display: inline-block; padding: 6px 12px; border: 1px solid #3f3f46; border-bottom: 0; background: #303030; cursor: pointer; }
    .tabs input:checked + label { background: #262626; font-weight: 600; }
    .tabs .panel { display: none; }
    #tab-html:checked ~ #panel-html, #tab-text:checked ~ #panel-text, #tab-raw:checked ~ #panel-raw { display: block; }
    iframe { width: 100%; height: 70vh; border: 1px solid #3f3f46; background: #fff; }
</style>
</head>
<body>
<main>
@yield('content')
</main>
</body>
</html>
