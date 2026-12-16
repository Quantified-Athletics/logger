<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title') · Local mail outbox</title>
<style>
    body { margin: 0; padding: 24px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 14px; color: #111827; background: #f9fafb; }
    main { max-width: 1100px; margin: 0 auto; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 16px; margin: 28px 0 8px; }
    .hint { color: #6b7280; margin: 0 0 16px; }
    .badge { display: inline-block; padding: 1px 6px; border-radius: 4px; background: #fef3c7; color: #92400e; font-size: 12px; }
    .badge-bad { background: #fee2e2; color: #991b1b; }
    table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #e5e7eb; }
    th, td { text-align: left; padding: 6px 10px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    th { background: #f3f4f6; font-weight: 600; }
    a { color: #2563eb; }
    pre { margin: 0; padding: 12px; background: #fff; border: 1px solid #e5e7eb; white-space: pre-wrap; word-break: break-word; font-family: Menlo, Consolas, monospace; font-size: 12px; }
    dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0 0 16px; padding: 12px; background: #fff; border: 1px solid #e5e7eb; }
    dt { font-weight: 600; color: #374151; }
    dd { margin: 0; }
    .tabs input { position: absolute; opacity: 0; }
    .tabs label { display: inline-block; padding: 6px 12px; border: 1px solid #e5e7eb; border-bottom: 0; background: #f3f4f6; cursor: pointer; }
    .tabs input:checked + label { background: #fff; font-weight: 600; }
    .tabs .panel { display: none; }
    #tab-html:checked ~ #panel-html, #tab-text:checked ~ #panel-text, #tab-raw:checked ~ #panel-raw { display: block; }
    iframe { width: 100%; height: 70vh; border: 1px solid #e5e7eb; background: #fff; }
</style>
</head>
<body>
<main>
@yield('content')
</main>
</body>
</html>
