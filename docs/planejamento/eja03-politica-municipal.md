# EJA03 - Configuração municipal e decisão acadêmica

## Escopo

Este bloco habilita a conferência e o registro de decisões acadêmicas
de conclusão do segundo segmento da EJA (código Inep 70).

Não habilita emissão de certificado.

As tabelas e as versões imutáveis são as da migração 000097.
Nenhuma política municipal é cadastrada automaticamente.

## Autoridade administrativa

A conta astuti_aplicacao mantém apenas SELECT em
eja_completion_policies.

Em produção, a publicação administrativa utiliza a conta
astuti_migracao, com configuração privada exclusiva do processo CLI.
Não alterar o .env da aplicação web, gravar credenciais em arquivos
versionados ou ampliar permissões PostgreSQL.

O operador indica a conta ativa da gestão municipal responsável
pela autorização administrativa.

O comando verifica a instalação municipal configurada, a carga mínima,
a sequência de versões e a existência dos componentes curriculares.

O operador deve ter em mãos o ato normativo aplicável e o currículo
formalmente aprovado. O comando não determina a validade jurídica
da norma inserida.

## Contrato do arquivo JSON

Campos obrigatórios:

- version: inteiro, começando em 1.
- required_hours: horas-relógio, inteiro ou decimal em texto,
  convertível exatamente em minutos inteiros. Mínimo de 1600.
- confirmation_role: school_director, school_secretary ou both.
  both significa que qualquer um dos dois perfis pode confirmar,
  sempre com vínculo ativo na própria escola.
- normative_reference: texto institucional do amparo normativo,
  de 10 a 1000 caracteres, sem dados de estudantes ou servidores.
- curricular_requirements: lista de unidades curriculares.

Cada unidade contém exclusivamente:

- unit_id: UUID estável da unidade curricular.
- component_id: UUID de curricular_components do município.
- area: linguagens, matematica, ciencias_natureza ou ciencias_humanas.
- module: número inteiro positivo do módulo.
- minutes: carga curricular positiva em minutos.

Os identificadores das unidades devem permanecer estáveis quando
o currículo continuar representando a mesma unidade curricular.
Não gerar nova identidade arbitrária a cada revisão da política.

A configuração precisa contemplar as quatro áreas do conhecimento
e a carga total exigida. A validação estrutural não substitui
a conferência da distribuição curricular conforme a norma aplicável.

## Exemplo exclusivamente fictício

Os UUIDs abaixo são exemplos. Não correspondem a componentes
existentes e precisam ser substituídos pelos identificadores do
currículo aprovado no município de demonstração.

```json
{
  "version": 1,
  "required_hours": 1600,
  "confirmation_role": "both",
  "normative_reference": "Norma municipal fictícia, exclusivamente para ensaio.",
  "curricular_requirements": [
    {
      "unit_id": "00000000-0000-4000-8000-000000000001",
      "component_id": "00000000-0000-4000-8000-000000000101",
      "area": "linguagens",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000002",
      "component_id": "00000000-0000-4000-8000-000000000102",
      "area": "matematica",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000003",
      "component_id": "00000000-0000-4000-8000-000000000103",
      "area": "ciencias_natureza",
      "module": 1,
      "minutes": 24000
    },
    {
      "unit_id": "00000000-0000-4000-8000-000000000004",
      "component_id": "00000000-0000-4000-8000-000000000104",
      "area": "ciencias_humanas",
      "module": 1,
      "minutes": 24000
    }
  ]
}
```

## Operação

Conferência, sem gravação:

```bash
php artisan astuti:eja-politica monte-sereno \
  --arquivo=/caminho/privado/politica-eja.json \
  --responsavel=gestao@example.invalid
```

Gravação explicitamente autorizada:

```bash
php artisan astuti:eja-politica monte-sereno \
  --arquivo=/caminho/privado/politica-eja.json \
  --responsavel=gestao@example.invalid \
  --confirmar=REGISTRAR-POLITICA-EJA
```

Os argumentos são fictícios e não constituem comando de implantação
em um município real.

Para revisar a política, preparar arquivo com a próxima versão.
Não editar ou apagar uma versão existente.

## Decisão escolar

A escola consulta matrículas da EJA em turmas encerradas.

A prévia oferece fontes candidatas por unidade curricular,
sem reconhecimento automático e sem aceitar horas informadas
pelo formulário.

A confirmação exige:

- perfil permitido pela política municipal;
- escopo na escola da matrícula;
- segundo fator recente, sem bypass;
- versão esperada da política e da decisão;
- ciência expressa da conferência curricular;
- validação das fontes pelo serviço EjaCompletionRecords.

Não salvar formulário ou referências acadêmicas em _old_input.
A prévia e o histórico não possuem acesso público ou cache.

A alteração posterior das fontes ou da política exige nova conferência.
A emissão futura deverá revalidar as evidências e verificar pendências,
sem revogar automaticamente documentos anteriormente emitidos.

## LGPD

O formulário recebe apenas identificadores administrativos,
decisão, motivo enumerado e data acadêmica.

Não são solicitados dados clínicos, diagnósticos, observações livres,
nomes de responsáveis ou arquivos pessoais.

O histórico é restrito à escola autorizada e não exibe documentos
originais, hashes das evidências ou registros de outras escolas.

A auditoria da política registra versão, carga mínima, perfil e
quantidade de unidades, sem copiar o texto normativo ou o currículo.
