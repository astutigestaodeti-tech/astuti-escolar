<?php

namespace App\Documents;

use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\School;
use App\Models\Tenant\StaffMember;

final class TranscriptInstitution
{
    public const TEMPLATE_VERSION = 1;

    public static function capture(School $school, string $slug): array
    {
        // Não use o cache de uma consulta anterior à transação de emissão.
        $profile = InstitutionProfile::query()->sharedLock()->find(1)
            ?? new InstitutionProfile(['department_name' => 'Secretaria Municipal de Educação']);
        $staff = StaffMember::query()->where('school_id', $school->id)->where('status', 'active')
            ->whereIn('role', ['director', 'secretary'])->orderBy('id')->sharedLock()->get()->groupBy('role');
        $signatories = [];
        foreach (['director' => 'Direção escolar', 'secretary' => 'Secretaria escolar'] as $role => $title) {
            $candidates = $staff->get($role, collect());
            // Não atribuir assinatura a uma pessoa escolhida arbitrariamente.
            $signatories[] = ['name' => $candidates->count() === 1 ? $candidates->first()->full_name : null, 'title' => $title];
        }

        $crest = null;
        if (preg_match('/\\A[a-z0-9-]+\\z/D', $slug) === 1) {
            $file = public_path('images/brasao-'.$slug.'.webp');
            if (is_file($file) && filesize($file) <= 262144) {
                $crest = base64_encode((string) file_get_contents($file));
            }
        }

        return [
            'crest_webp' => $crest,
            'department_name' => $profile->department_name,
            'school_address' => $school->addressLine(),
            'department_address' => $profile->addressLine(),
            'contacts' => array_values(array_filter([
                $profile->formattedCnpj() ? 'CNPJ '.$profile->formattedCnpj() : null,
                $profile->formattedPhone() ? 'Telefone '.$profile->formattedPhone() : null,
                $profile->email,
                $profile->displayWebsite(),
            ])),
            // O Censo informa situação de regulamentação, não o número do ato.
            // Não transformar situação cadastral em ato de autorização.
            'authorization_act' => null,
            'signatories' => $signatories,
        ];
    }
}
