<?php

namespace Database\Seeders;

use App\Models\Client;
use App\Models\Examinee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportarClientesEvaluados2026Seeder extends Seeder
{
    private function key(?string $value): string
    {
        return trim(preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii($value ?? ''))));
    }

    public function run(): void
    {
        $file = storage_path('app/importaciones/opalo_datos_2026.json');
        if (! is_file($file) || ! is_readable($file)) {
            throw new RuntimeException('No se encontró o no se puede leer el archivo de importación.');
        }

        $data = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (! isset($data['companies'], $data['candidates']) || ! is_array($data['companies']) || ! is_array($data['candidates'])) {
            throw new RuntimeException('El archivo de importación no tiene la estructura esperada.');
        }
        if (($data['target_year'] ?? null) !== 2026) {
            throw new RuntimeException('El archivo no está identificado como datos de 2026.');
        }
        foreach ($data['candidates'] as $candidate) {
            if (($candidate['year'] ?? null) !== 2026) {
                throw new RuntimeException('Se encontró un evaluado fuera del filtro 2026.');
            }
        }

        $role = Role::where('name', 'client')->firstOrFail();
        $execute = getenv('OPALO_IMPORTAR_EJECUTAR') === '1';
        $aliases = [
            'SEVER' => 'SOLUCIONES SEVER',
            'EMDL' => 'TRANSPORTES EMDL',
            'REGIOMAR' => 'TRANSPORTES REGIOMAR',
            'ASSAM' => 'GRUPO ASSAM',
            'ROAD FISH' => 'ROADFISH',
        ];
        $report = [
            'target_year' => 2026,
            'mode' => $execute ? 'ejecucion' : 'simulacion',
            'clients_created' => 0, 'users_created' => 0, 'examinees_created' => 0,
            'clients_existing' => 0, 'users_existing' => 0, 'examinees_existing' => 0,
            'pending_clients' => [], 'pending_examinees' => [], 'notices' => [],
            'source_incomplete_rows' => $data['excluded_rows'] ?? [],
            'unresolved_date_rows' => $data['unresolved_date_rows'] ?? [],
        ];

        DB::beginTransaction();
        try {
            $clientsByName = [];
            foreach (Client::withTrashed()->get() as $client) {
                $clientsByName[$this->key($client->company_name)][] = $client;
            }

            $sourceGroups = [];
            foreach ($data['companies'] as $source) {
                $sourceGroups[$this->key($source['company'] ?? '')][] = $source;
            }
            $sourceRfcCompanies = [];
            foreach ($sourceGroups as $sourceKey => $group) {
                foreach ($group as $source) {
                    $sourceRfc = strtoupper(trim((string) ($source['rfc'] ?? '')));
                    if ($sourceRfc !== '' && preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $sourceRfc)) {
                        $sourceRfcCompanies[$sourceRfc][$sourceKey] = true;
                    }
                }
            }
            $eligibleCompanies = [];
            foreach ($sourceGroups as $key => $group) {
                $validRows = array_values(array_filter($group, fn ($row) => filter_var($row['email'] ?? '', FILTER_VALIDATE_EMAIL)));
                $source = $validRows[0] ?? $group[0];
                $companyName = trim((string) ($source['company'] ?? ''));
                $email = strtolower(trim((string) ($source['email'] ?? '')));
                $rfc = strtoupper(trim((string) ($source['rfc'] ?? '')));
                $fiscalRegime = trim((string) ($source['fiscal_regime'] ?? '')) ?: null;
                $where = ['row' => $source['row'] ?? null, 'company' => $companyName];
                $matches = $clientsByName[$key] ?? [];

                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $report['pending_clients'][] = $where + ['reason' => 'Correo faltante o no válido'];
                    continue;
                }
                $distinctEmails = array_unique(array_map(fn ($row) => strtolower(trim($row['email'])), $validRows));
                if (count($distinctEmails) > 1) {
                    $report['pending_clients'][] = $where + ['reason' => 'Correos diferentes en filas repetidas'];
                    continue;
                }
                if ($key === '' || count($matches) > 1 || (count($matches) === 1 && $matches[0]->trashed())) {
                    $report['pending_clients'][] = $where + ['reason' => 'Nombre vacío, duplicado o cliente eliminado'];
                    continue;
                }

                $client = $matches[0] ?? null;
                if ($client) {
                    $report['clients_existing']++;
                } else {
                    if ($rfc !== '' && ! preg_match('/^[A-ZÑ&]{3,4}[0-9]{6}[A-Z0-9]{3}$/u', $rfc)) {
                        $report['notices'][] = $where + ['reason' => 'RFC no válido: se dejó vacío'];
                        $rfc = '';
                    }
                    if ($rfc !== '' && count($sourceRfcCompanies[$rfc] ?? []) > 1) {
                        $report['pending_clients'][] = $where + ['reason' => 'RFC repetido entre empresas diferentes en el Excel'];
                        continue;
                    }
                    if ($rfc !== '' && Client::withTrashed()->where('rfc', $rfc)->exists()) {
                        $report['pending_clients'][] = $where + ['reason' => 'RFC ya utilizado por otro cliente'];
                        continue;
                    }
                    $existingEmail = User::withTrashed()->where('email', $email)->first();
                    if ($existingEmail) {
                        $report['pending_clients'][] = $where + ['reason' => 'Correo de acceso ya utilizado por otro usuario'];
                        continue;
                    }
                    $client = Client::create([
                        'company_name' => $companyName,
                        'contact_email' => $email,
                        'rfc' => $rfc ?: null,
                        'fiscal_regime' => $fiscalRegime,
                        'is_active' => true,
                    ]);
                    $clientsByName[$key][] = $client;
                    $report['clients_created']++;
                }

                $eligibleCompanies[$key] = true;

                if (User::withTrashed()->where('client_id', $client->id)->exists()) {
                    $report['users_existing']++;
                    continue;
                }
                // El correo registrado en la empresa existente es la fuente de verdad.
                $accessEmail = strtolower(trim((string) $client->contact_email));
                if (! filter_var($accessEmail, FILTER_VALIDATE_EMAIL) || User::withTrashed()->where('email', $accessEmail)->exists()) {
                    $report['pending_clients'][] = $where + ['reason' => 'Acceso pendiente: correo no válido o ya utilizado'];
                    continue;
                }
                User::create([
                    'client_id' => $client->id,
                    'role_id' => $role->id,
                    'name' => $client->trade_name ?: $client->company_name,
                    'email' => $accessEmail,
                    'password' => Hash::make('password'),
                ]);
                $report['users_created']++;
            }

            $existingNames = [];
            foreach (Examinee::withTrashed()->get(['id', 'client_id', 'full_name']) as $examinee) {
                $existingNames[$examinee->client_id][$this->key($examinee->full_name)] = true;
            }

            foreach ($data['candidates'] as $source) {
                $companyKey = $this->key($source['company'] ?? '');
                $companyKey = $aliases[$companyKey] ?? $companyKey;
                $personName = trim((string) ($source['name'] ?? ''));
                $personKey = $this->key($personName);
                $matches = $clientsByName[$companyKey] ?? [];
                if (! isset($eligibleCompanies[$companyKey]) || $personKey === '' || count($matches) !== 1 || $matches[0]->trashed()) {
                    $report['pending_examinees'][] = [
                        'company' => $source['company'] ?? '', 'name' => $personName,
                        'sources' => $source['sources'] ?? [],
                        'reason' => 'Empresa sin coincidencia única y activa',
                    ];
                    continue;
                }
                $client = $matches[0];
                if (isset($existingNames[$client->id][$personKey])) {
                    $report['examinees_existing']++;
                    continue;
                }
                do {
                    $fileNumber = 'EXP-'.now()->year.'-'.strtoupper(Str::random(5));
                } while (Examinee::withTrashed()->where('file_number', $fileNumber)->exists());
                Examinee::create([
                    'client_id' => $client->id, 'full_name' => $personName,
                    'position' => 'No proporcionado', 'phone' => 'No proporcionado',
                    'file_number' => $fileNumber, 'status' => 'registered',
                ]);
                $existingNames[$client->id][$personKey] = true;
                $report['examinees_created']++;
            }

            $reportFile = storage_path('app/importaciones/reporte_importacion_opalo_2026.json');
            if (file_put_contents($reportFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                throw new RuntimeException('No fue posible guardar el reporte de importación.');
            }
            chmod($reportFile, 0600);
            if ($execute) DB::commit(); else DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->command->info($execute ? 'Importación terminada.' : 'Simulación terminada; no se guardaron cambios en la base de datos.');
        $this->command->line('Empresas nuevas: '.$report['clients_created'].' | Usuarios nuevos: '.$report['users_created'].' | Evaluados nuevos: '.$report['examinees_created']);
        $this->command->line('Empresas para revisión: '.count($report['pending_clients']).' | Evaluados para revisión: '.count($report['pending_examinees']));
        $this->command->line('Reporte privado: '.$reportFile);
    }
}