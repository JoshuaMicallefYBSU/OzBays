@props(['data'])
{{-- Pretty-printed, coloured JSON example - <x-json :data="$array" /> --}}
@php
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $json = preg_replace_callback('/^ +/m', fn ($m) => str_repeat(' ', intdiv(strlen($m[0]), 2)), $json); // 2 space indent

    // Strings are matched first, so numbers and words inside them are left alone
    $html = preg_replace_callback(
        '/(&quot;(?:(?!&quot;).)*&quot;)(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d+)?/',
        function ($m) {
            if (($m[1] ?? '') !== '') {
                return '<span class="'.(isset($m[2]) ? 'oz-json-key' : 'oz-json-string').'">'.$m[1].'</span>'.($m[2] ?? '');
            }

            return '<span class="'.(isset($m[3]) ? 'oz-json-word' : 'oz-json-number').'">'.$m[0].'</span>';
        },
        e($json)
    );
@endphp
<pre {{ $attributes->merge(['class' => 'oz-json']) }}><code>{!! $html !!}</code></pre>
