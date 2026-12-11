@props(['embedded' => false])
<img
    src="{{ $embedded ? 'data:image/webp;base64,'.base64_encode(file_get_contents(public_path(config('audit.branding_logo')))) : asset(config('audit.branding_logo')) }}"
    alt="Allimedia.cz"
    width="1400"
    height="400"
    {{ $attributes->class(['block h-auto w-48 max-w-full']) }}
>
