@props(['name'])
<svg aria-hidden="true" {{ $attributes->class('icon') }}><use href="/assets/icons.svg#{{ $name }}"/></svg>
