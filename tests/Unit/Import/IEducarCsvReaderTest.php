<?php

namespace Tests\Unit\Import;

use App\Import\IEducar\IEducarCsvContract;
use App\Import\IEducar\IEducarCsvException;
use App\Import\IEducar\IEducarCsvReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IEducarCsvReaderTest extends TestCase
{
    private function read(string $content, string $kind = 'alunos'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'astuti-ieducar-');
        file_put_contents($path, $content);

        try {
            return (new IEducarCsvReader)->read($path, $kind);
        } finally {
            unlink($path);
        }
    }

    public function test_fixtures_nativas_ficticias_preservam_ids_e_repeticoes(): void
    {
        $reader = new IEducarCsvReader;
        $base = __DIR__.'/../../Fixtures/ieducar-monte-sereno/';
        $students = $reader->read($base.'alunos.csv', 'alunos');
        $enrollments = $reader->read($base.'matriculas.csv', 'matriculas');

        $this->assertCount(2, $students['rows']);
        $this->assertSame('0001', $students['rows'][0]['fields']['student_id']);
        $this->assertSame('0007|0008', $students['rows'][0]['fields']['school_class_id']);
        $this->assertSame('0009', $students['rows'][0]['fields']['mother.id']);
        $this->assertSame('0009', $students['rows'][1]['fields']['mother.id']);
        $this->assertSame('UTF-8', $students['encoding']);
        $this->assertSame(hash_file('sha256', $base.'alunos.csv'), $students['sha256']);
        $this->assertCount(3, $enrollments['rows']);
        $this->assertSame(['0010', '0010', '0011'], array_map(fn (array $row): string => $row['fields']['registration_id'], $enrollments['rows']));
        $this->assertSame('Remanejado', $enrollments['rows'][0]['fields']['status_text']);
        $this->assertSame('', $enrollments['rows'][1]['fields']['registration_out']);
    }

    public function test_utf8_bom_virgulas_aspas_e_linha_vazia(): void
    {
        $raw = "\xEF\xBB\xBFstudent_id,name,date_of_birth,cpf\r\n0003,\"Aluno, \"\"Fictício\"\"\",,\r\n\r\n0004,Estudante Fictício,2019-01-02,\r\n";
        $result = $this->read($raw);

        $this->assertSame(',', $result['delimiter']);
        $this->assertSame('UTF-8', $result['encoding']);
        $this->assertSame(hash('sha256', $raw), $result['sha256']);
        $this->assertSame(['student_id' => '0003', 'name' => 'Aluno, "Fictício"', 'date_of_birth' => '', 'cpf' => ''], $result['rows'][0]['fields']);
        $this->assertSame(4, $result['rows'][1]['line']);
    }

    public function test_windows_1252_e_ponto_e_virgula(): void
    {
        $raw = iconv('UTF-8', 'Windows-1252', "ID Aluno;Nome;Data de nascimento;Nome da mãe\r0005;\"João; Fictício\";;Mãe Fictícia\r");
        $result = $this->read($raw);

        $this->assertSame('Windows-1252', $result['encoding']);
        $this->assertSame(';', $result['delimiter']);
        $this->assertSame('João; Fictício', $result['rows'][0]['fields']['name']);
        $this->assertSame('Mãe Fictícia', $result['rows'][0]['fields']['mother.name']);
    }

    public function test_colunas_podem_mudar_de_ordem_e_opcionais_nao_sao_inventadas(): void
    {
        $result = $this->read("Nome;Data de nascimento;ID Aluno\nAluno Fictício;;0006");

        $this->assertSame(['name', 'date_of_birth', 'student_id'], $result['columns']);
        $this->assertArrayNotHasKey('cpf', $result['rows'][0]['fields']);
    }

    #[DataProvider('forbiddenColumns')]
    public function test_recusa_colunas_fora_do_escopo_sem_expor_dados(string $column): void
    {
        try {
            $this->read("student_id;name;date_of_birth;".$column."\n0001;Aluno Fictício;;VALOR_FICTICIO_NAO_EXIBIR\n");
            $this->fail('Coluna não autorizada deveria ser recusada.');
        } catch (IEducarCsvException $exception) {
            $this->assertSame('Cabeçalho contém coluna proibida ou não autorizada.', $exception->getMessage());
            $this->assertStringNotContainsString('VALOR_FICTICIO_NAO_EXIBIR', $exception->getMessage());
        }
    }

    public static function forbiddenColumns(): array
    {
        return array_map(fn (string $column): array => [$column], [
            'Deficiências', 'disabilities.disabilities', 'CID', 'Laudo', 'Número SUS', 'sus',
            'Altura', 'Peso', 'Renda Mensal', 'monthly_income', 'Renda Mensal da mãe',
            'father.monthly_income', 'Logradouro', 'place.address', 'CEP', 'Latitude',
            'Localização Diferenciada de Residência', 'localization_type', 'moradia',
            'Benefícios', 'benefits.benefits', 'Assistência social', 'NIS (PIS/PASEP)',
            'Raça', 'Religião', 'Foto', 'observacao', 'coluna_desconhecida',
        ]);
    }

    #[DataProvider('invalidFiles')]
    public function test_recusas_estruturais(string $content, string $message, string $kind = 'alunos'): void
    {
        $this->expectException(IEducarCsvException::class);
        $this->expectExceptionMessage($message);

        $this->read($content, $kind);
    }

    public static function invalidFiles(): array
    {
        $header = "student_id;name;date_of_birth\n";

        return [
            'vazio' => ['', 'cabeçalho obrigatório'],
            'sem registros' => [$header, 'não contém registros'],
            'sem cabeçalho' => ["0001;Aluno Fictício;2019-01-01\n", 'coluna proibida'],
            'sem coluna obrigatória' => ["student_id;name\n1;Aluno Fictício\n", 'colunas obrigatórias'],
            'duplicado por alias' => ["student_id;ID Aluno;name;date_of_birth\n1;1;Aluno Fictício;\n", 'coluna duplicada'],
            'separador ambíguo' => ["student_id;name,date_of_birth\n", 'separador'],
            'tabulação' => ["student_id\tname\tdate_of_birth\n", 'caracteres de controle'],
            'byte indefinido' => [$header."1;Fict\x81cio;\n", 'Codificação inválida'],
            'bom inválido' => ["\xEF\xBB\xBF".$header."1;Fict\xE9cio;\n", 'Codificação inválida'],
            'utf16' => ["\xFF\xFEs\x00t\x00", 'caracteres de controle'],
            'nul' => [$header."1;Aluno\x00;\n", 'caracteres de controle'],
            'bom interno' => [$header."1;Aluno\xEF\xBB\xBF;\n", 'caracteres de controle'],
            'aspas abertas' => [$header."1;\"Aluno\n2;Outro;\n", 'Aspas inválidas'],
            'aspas internas' => [$header."1;Al\"uno;\n", 'Aspas inválidas'],
            'apos aspas' => [$header."1;\"Aluno\"x;\n", 'Aspas inválidas'],
            'faltam células' => [$header."1;Aluno\n", 'Quantidade de colunas divergente'],
            'sobram células' => [$header."1;Aluno;;extra\n", 'Quantidade de colunas divergente'],
            'campo longo' => [$header.'1;'.str_repeat('A', IEducarCsvReader::MAX_CELL_BYTES + 1).";\n", 'Campo acima do limite'],
            'colunas demais' => [$header.str_repeat('x;', IEducarCsvReader::MAX_COLUMNS)."x\n", 'Colunas em excesso'],
            'matrícula incompleta' => [$header."1;Aluno;\n", 'colunas obrigatórias', 'matriculas'],
            'tipo desconhecido' => [$header, 'Tipo de exportação', 'historicos'],
            'tipo errado' => ["student_id;name;date_of_birth;registration_id\n1;Aluno;;2\n", 'coluna proibida'],
        ];
    }

    public function test_limite_de_bytes(): void
    {
        $this->expectException(IEducarCsvException::class);
        $this->expectExceptionMessage('limite de tamanho');

        $this->read(str_repeat('x', IEducarCsvReader::MAX_BYTES + 1));
    }

    public function test_limite_de_linhas_inclui_vazias(): void
    {
        $this->expectException(IEducarCsvException::class);
        $this->expectExceptionMessage('limite de linhas');

        $this->read("student_id;name;date_of_birth\n".str_repeat("\n", IEducarCsvReader::MAX_ROWS)."1;Aluno;\n");
    }

    public function test_aceita_exatamente_o_limite_de_linhas(): void
    {
        $result = $this->read("student_id;name;date_of_birth\n".str_repeat("1;Aluno Fictício;\n", IEducarCsvReader::MAX_ROWS));

        $this->assertCount(IEducarCsvReader::MAX_ROWS, $result['rows']);
    }

    public function test_arquivo_inexistente_sem_expor_caminho(): void
    {
        $this->expectException(IEducarCsvException::class);
        $this->expectExceptionMessage('Não foi possível ler o arquivo CSV local.');

        (new IEducarCsvReader)->read(__DIR__.'/arquivo-ficticio-inexistente.csv', 'alunos');
    }

    public function test_todos_os_rotulos_autorizados_tem_alias_sem_colisao(): void
    {
        foreach (['alunos', 'matriculas'] as $kind) {
            $fields = IEducarCsvContract::fields($kind);
            $result = $this->read(implode(';', $fields)."\n".implode(';', array_fill(0, count($fields), 'x'))."\n", $kind);

            $this->assertSame(array_keys($fields), $result['columns']);
        }
    }
}
