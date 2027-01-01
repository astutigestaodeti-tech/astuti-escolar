@extends('layouts.municipal')

@section('title', 'Prévia de unificação')

@section('content')
    <div class="folha-titulo">
        <div><h1>Prévia de unificação</h1><p>Confira os dois cadastros. Os campos do cadastro mantido não serão copiados nem alterados.</p></div>
        <a class="botao secundario" href="{{ route('students.merges.index', ['municipio' => $municipality->slug]) }}">Voltar</a>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Comparação dos cadastros</h2></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th>Campo</th><th>Mantido</th><th>Duplicado</th><th>Conferência</th></tr></thead>
                <tbody>
                @foreach (['full_name' => 'Nome', 'birth_date' => 'Nascimento', 'cpf' => 'CPF', 'ra' => 'RA', 'rg_number' => 'RG', 'birth_certificate' => 'Certidão'] as $field => $label)
                    <tr><th scope="row">{{ $label }}</th><td>{{ $plan['kept'][$field] ?? 'Não informado' }}</td><td>{{ $plan['merged'][$field] ?? 'Não informado' }}</td><td>@if ($plan['differences'][$field])<strong>Difere</strong>@else Igual @endif</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Referências do cadastro duplicado</h2></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th>Registro</th><th>Passa para o cadastro mantido</th><th>Fica no cadastro duplicado</th></tr></thead>
                <tbody>
                @foreach ($plan['counts'] as $table => $counts)
                    <tr><td>{{ \App\Students\StudentMergeInventory::label($table) }}</td><td>{{ $counts['move'] }}</td><td>{{ $counts['stay'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Confirmar unificação</h2></div>
        <div class="folha-corpo">
            @foreach (array_merge($plan['blockers'], session('merge_errors', [])) as $message)
                <p role="alert">{{ $message }}</p>
            @endforeach
            @foreach ($plan['warnings'] as $message)
                <p role="alert">{{ $message }}</p>
            @endforeach
            @if ($plan['blockers'] === [])
                <form method="POST" action="{{ route('students.merges.store', ['municipio' => $municipality->slug]) }}" class="formulario">
                    @csrf
                    <input type="hidden" name="mantido" value="{{ $plan['kept']['id'] }}">
                    <input type="hidden" name="origem" value="{{ $plan['merged']['id'] }}">
                    <input type="hidden" name="preview_sha256" value="{{ $plan['sha256'] }}">
                    @if ($plan['requires_acknowledgement'])
                        <label><input type="checkbox" name="ciencia" value="1" required> Estou ciente das diferenças e dos avisos apresentados nesta prévia.</label>
                    @endif
                    <div class="formulario-campo largo"><label class="rotulo" for="motivo">Motivo (10 a 500 caracteres, sem informações pessoais ou clínicas)</label><textarea class="entrada" id="motivo" name="motivo" rows="3" minlength="10" maxlength="500" required></textarea></div>
                    <button class="botao" type="submit">Confirmar unificação</button>
                </form>
            @else
                <p>Operação bloqueada. Nenhuma referência será alterada.</p>
            @endif
        </div>
    </section>
@endsection
