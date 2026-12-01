@if ($frequency === [])<p>Não informado</p>@endif
<dl>
    @foreach ($frequency as $item)
        <div><dt>{{ $item['name'] }}</dt><dd>{{ \App\Academics\ComponentAttendance::display($item) }}</dd></div>
    @endforeach
</dl>
