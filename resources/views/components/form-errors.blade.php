@if($errors->any())
    <ul role="alert" class="error list-inside list-disc">
        @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
    </ul>
@endif
