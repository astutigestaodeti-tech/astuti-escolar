<?php

namespace App\Import\IEducar;

/** Lista fechada de campos da exportação de dados 2.12; não é um cadastro. */
class IEducarCsvContract
{
    private const COMMON = [
        'student_id' => 'ID Aluno',
        'id' => 'ID Pessoa',
        'name' => 'Nome',
        'date_of_birth' => 'Data de nascimento',
        'social_name' => 'Nome social e/ou afetivo',
        'cpf' => 'CPF',
        'registration_code_id' => 'Código da Rede Estadual (RA)',
        'inep_id' => 'Código INEP (Aluno)',
        'codigo_sistema' => 'Código Sistema',
        'school_id' => 'ID Escola',
        'school_inep' => 'Código INEP',
        'school_class_id' => 'ID Turma',
        'grade_id' => 'ID Série',
        'course_id' => 'ID Curso',
        'school' => 'Escola',
        'school_class' => 'Turma',
        'grade' => 'Série',
        'course' => 'Curso',
        'year' => 'Ano',
        'period' => 'Turno',
        'modalidade_ensino' => 'Modalidade de ensino cursada',
        'mother.id' => 'ID da mãe',
        'mother.name' => 'Nome da mãe',
        'mother.cpf' => 'CPF da mãe',
        'mother.email' => 'E-mail da mãe',
        'mother.phone' => 'Telefones da mãe',
        'father.id' => 'ID do pai',
        'father.name' => 'Nome do pai',
        'father.cpf' => 'CPF do pai',
        'father.email' => 'E-mail do pai',
        'father.phone' => 'Telefones do pai',
        'guardian.id' => 'ID do responsável',
        'guardian.name' => 'Nome do responsável',
        'guardian.cpf' => 'CPF do responsável',
        'guardian.email' => 'E-mail do responsável',
        'guardian.phone' => 'Telefones do responsável',
    ];

    private const ENROLLMENT = [
        'registration_id' => 'ID Matrícula',
        'registration_date' => 'Data da Matrícula',
        'registration_out' => 'Data de saída da matrícula',
        'registration_school_out' => 'Data de saída da Escola',
        'status_text' => 'Situação da Matrícula',
        'school_class_stage' => 'Etapa Educacenso',
    ];

    public static function fields(string $kind): array
    {
        return match ($kind) {
            'alunos' => self::COMMON,
            'matriculas' => self::COMMON + self::ENROLLMENT,
            default => throw new IEducarCsvException('Tipo de exportação não suportado.'),
        };
    }

    public static function required(string $kind): array
    {
        return match ($kind) {
            'alunos' => ['student_id', 'name', 'date_of_birth'],
            'matriculas' => ['registration_id', 'student_id', 'school_id', 'school_class_id', 'year', 'status_text'],
            default => throw new IEducarCsvException('Tipo de exportação não suportado.'),
        };
    }
}
