@props([
    'number',
])

<span
    {{ $attributes->merge([
        'class' => 'select-none focus:outline-none focus:ring-1 focus:ring-pink-500/50 rounded',
    ]) }}
    data-protected-tracking-number="true"
    tabindex="0"
    style="user-select: none; -webkit-user-select: none; -moz-user-select: none; -ms-user-select: none;"
    oncopy="return false;"
    oncut="return false;"
    onpaste="return false;"
    oncontextmenu="return false;"
    ondragstart="return false;"
    onselectstart="return false;"
    onkeydown="if ((event.ctrlKey || event.metaKey) && event.key && ['c', 'x', 'v'].includes(event.key.toLowerCase())) { event.preventDefault(); event.stopPropagation(); return false; }"
>{{ $number }}</span>
