@extends('layouts.municipal')

@section('title', 'Certificados de conclusão')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho"><h1>Certificados de conclusão</h1></div>
        <div class="folha-corpo">
            <p>Selecione uma matrícula para consultar a elegibilidade e os documentos emitidos. A conclusão precisa estar confirmada no encerramento da última etapa.</p>
            <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
                <table>
                    <thead><tr><th>Aluno</th><th>Ano letivo</th><th>Turma</th><th>Ação</th></tr></thead>
                    <tbody>
                        @forelse ($entries as $entry)
                            <tr><td>{{ $entry->student->full_name }}</td><td>{{ $entry->schoolYear?->year }}</td><td>{{ $entry->schoolClass?->name }}</td><td><a href="{{ route('school.students.certificates.create', [$municipality->slug, $school->id, $entry->student_id]) }}">Consultar</a></td></tr>
                        @empty
                            <tr><td colspan="4">Nenhuma matrícula disponível.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $entries->links() }}
        </div>
    </section>
@endsection
