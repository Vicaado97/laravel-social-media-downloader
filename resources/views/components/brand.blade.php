@php($brand = \App\Models\ServiceSetting::settings())
<a class="brand" href="/" aria-label="{{ $brand['name'] }} home"><img src="{{ $brand['logo'] ? '/brand/'.$brand['logo'] : '/assets/mark.svg' }}" width="42" height="35" alt="">{{ $brand['name'] }}</a>
