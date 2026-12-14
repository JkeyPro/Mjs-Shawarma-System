<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} report</title>
    <style>
        body { color: #2f2924; font-family: DejaVu Sans, sans-serif; font-size: 9px; }
        h1 { color: #8f1d22; font-size: 20px; margin: 0 0 6px; }
        .range { background: #fff3cc; margin-bottom: 12px; padding: 8px; }
        .note { color: #625a52; margin-bottom: 12px; }
        table { border-collapse: collapse; width: 100%; }
        th { background: #8f1d22; color: #fff; text-align: left; }
        th, td { border: 1px solid #e4d8c8; padding: 6px; vertical-align: top; }
        tr:nth-child(even) { background: #fffaf0; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="range">
        Business date range: {{ $dateRange['from'] }} to {{ $dateRange['to'] }} (Asia/Manila)
    </div>
    <p class="note">This PDF displays up to 100 report rows. Use the CSV export for the complete result set.</p>
    <table>
        <thead>
            <tr>
                @foreach ($headers as $header)
                    <th>{{ str($header)->replace('_', ' ')->title() }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach (array_values((array) $row) as $value)
                        <td>{{ $value }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">No records found for this date range.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
