@if($errors->any())<div class="notice error" role="alert"><strong>Kiểm tra lại thông tin</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
