<?php

namespace Tests\Unit;

use App\PrimeiraInfancia\Identity;
use App\PrimeiraInfancia\Intake;
use App\PrimeiraInfancia\Matcher;
use InvalidArgumentException;
use Tests\TestCase;

final class PrimeiraInfanciaIdentityTest extends TestCase
{
    public function test_normalizacao_e_pontuacao_explicavel(): void
    {
        $this->assertSame('crianca ficticia alfa', Identity::name('  CRIANÇA da Fictícia  Alfa '));
        $matcher = new Matcher;
        $row = ['nome_crianca' => 'Criança Fictícia Alfa', 'data_nascimento' => '2023-03-04', 'responsavel' => 'Pessoa Fictícia Alfa'];
        $high = $matcher->score($row, 'Criança da Fictícia Alfa', '2023-03-04', 'Pessoa Fictícia Alfa');
        $this->assertSame('high', $high['confidence']);
        $this->assertContains('birth_exact', $high['criteria']);
        $possible = $matcher->score($row, 'Criança Fictícia Alfa', '2023-04-03', 'Pessoa Fictícia Alfa');
        $this->assertSame('possible', $possible['confidence']);
        $this->assertContains('birth_swapped', $possible['criteria']);
        $this->assertNull($matcher->score($row, 'Outra Pessoa', '2022-08-22', 'Outro Nome'));
        $this->assertNull(Matcher::swapped('2023-01-31'));
    }

    public function test_nis_digito_e_hmac_separado_por_municipio(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
        $this->assertTrue(Identity::validNis('00000000019'));
        $this->assertFalse(Identity::validNis('00000000018'));
        $this->assertFalse(Identity::validNis('00000000000'));
        $this->assertNotSame(Identity::nisHmac('a', '00000000019'), Identity::nisHmac('b', '00000000019'));
        $this->assertSame(64, strlen(Identity::nisHmac('a', '00000000019')));
    }

    public function test_csv_latin1_e_separador_virgula(): void
    {
        $csv = implode(',', Intake::COLUMNS)."\nCriança Fictícia,2023-03-04,Pessoa Fictícia,,Bairro Teste,,sem_informacao,\n";
        [$rows, $errors] = (new Intake)->csv(mb_convert_encoding($csv, 'ISO-8859-1', 'UTF-8'));
        $this->assertSame([], $errors);
        $this->assertSame('Criança Fictícia', $rows[2]['nome_crianca']);
        [$rows, $errors] = (new Intake)->csv(implode(';', Intake::COLUMNS)."\nlinha;incompleta\n");
        $this->assertSame([], $rows);
        $this->assertArrayHasKey(2, $errors);
    }

    public function test_datas_e_cabecalho_tolerante_sem_colunas_extras(): void
    {
        $this->assertSame('2023-03-04', Intake::date('04/03/2023')->toDateString());
        $this->assertNull(Intake::date('31/02/2023'));
        $header = ' Nome da criança ; DATA DE NASCIMENTO ; RESPONSÁVEL FAMILIAR ; Telefone ; Território ; Endereço ; Situação a verificar ; NIS';
        [$rows, $errors] = (new Intake)->csv($header."\nCriança Fictícia;04/03/2023;Pessoa Fictícia;;Vila Fictícia;;sem_informacao;\n");
        $this->assertSame([], $errors);
        $this->assertSame('04/03/2023', $rows[2]['data_nascimento']);
        $this->assertSame('vila ficticia', Intake::territoryKey(' VILA  Fictícia '));
        $this->expectException(InvalidArgumentException::class);
        (new Intake)->csv($header."; RÊNDA FAMILIAR\n");
    }

    public function test_csv_recusa_coluna_de_renda(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Intake)->csv(implode(';', Intake::COLUMNS).";renda\n");
    }

    public function test_csv_recusa_excesso_de_tamanho(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Intake)->csv(str_repeat('x', Intake::MAX_BYTES + 1));
    }
}
