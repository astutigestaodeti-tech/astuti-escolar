@extends('layouts.municipal')

@section('title', 'Emissão de certificado')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho"><h1>Emissão de certificado</h1></div>
        <div class="folha-corpo">
            <p>{{ $student->full_name }}</p>
            <a class="botao secundario" href="{{ route('school.certificates.index', [$municipality->slug, $school->id]) }}">Voltar</a>
            @if ($errors->has('certificado')) <p role="alert">{{ $errors->first('certificado') }}</p> @endif
            @if (session('status')) <p role="status">{{ session('status') }}</p> @endif
            @if ($entries->isEmpty())
                <p>Nenhuma matrícula concluída aguarda emissão. Documentos já emitidos aparecem abaixo para reimpressão.</p>
            @else
                <form method="POST" action="{{ route('school.students.certificates.store', [$municipality->slug, $school->id, $student->id]) }}">
                    @csrf
                    <label class="rotulo" for="matricula">Matrícula concluída</label>
                    <select class="entrada" id="matricula" name="matricula" required>
                        @foreach ($entries as $entry)
                            <option value="{{ $entry->id }}">{{ $entry->schoolYear->year }} - {{ \App\Models\Tenant\IssuedDocument::CERTIFICATES[\App\Documents\CompletionCertificate::kind($entry)] }}</option>
                        @endforeach
                    </select>
                    @foreach (['livro' => 'Livro', 'folha' => 'Folha', 'registro' => 'Registro'] as $field => $label)
                        <label class="rotulo" for="{{ $field }}">{{ $label }} (opcional)</label>
                        <input class="entrada" id="{{ $field }}" name="{{ $field }}" maxlength="40">
                    @endforeach
                    <p>Confira os dados. A emissão é definitiva e exige segundo fator recente.</p>
                    <button class="botao" type="submit">Emitir documento</button>
                </form>
            @endif
            <h2>Documentos emitidos</h2>
            @forelse ($documents as $document)
                <article>
                    <p>{{ \App\Models\Tenant\IssuedDocument::CERTIFICATES[$document->kind] }} - {{ $document->issued_at->format('d/m/Y H:i') }} - {{ $document->revoked_at ? 'Revogado' : 'Válido' }}</p>
                    <a href="{{ route('school.students.certificates.show', [$municipality->slug, $school->id, $student->id, $document->id]) }}">Abrir documento</a>
                    @if (! $document->revoked_at)
                        <form method="POST" action="{{ route('school.students.certificates.revoke', [$municipality->slug, $school->id, $student->id, $document->id]) }}">
                            @csrf
                            <label class="rotulo" for="motivo-{{ $document->id }}">Motivo administrativo da revogação</label>
                            <input class="entrada" id="motivo-{{ $document->id }}" name="motivo" required minlength="10" maxlength="500">
                            <button class="botao secundario" type="submit">Revogar definitivamente</button>
                        </form>
                    @endif
                </article>
            @empty
                <p>Nenhum documento emitido.</p>
            @endforelse
        </div>
    </section>
@endsection
