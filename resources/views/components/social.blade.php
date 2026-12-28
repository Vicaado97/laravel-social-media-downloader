@props(['name'])
@php
    $known = in_array($name, ['instagram','facebook','x','pinterest','tiktok','reddit','snapchat','bluesky','vimeo','telegram','dailymotion','twitch','tumblr','youtube','mastodon','imgur','flickr','giphy','vk','bilibili','loom']);
@endphp
<span class="social {{ $name }}" aria-hidden="true"><x-icon :name="$known ? 'brand-'.$name : 'globe'"/></span>
