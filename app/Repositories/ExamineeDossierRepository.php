<?php

namespace App\Repositories;

use App\Models\Examinee;
use App\Models\ExamineeDocument;
use App\Models\PsychometricTest;
use App\Models\ExamineeReference;
use Illuminate\Support\Facades\DB;

class ExamineeDossierRepository
{
    public function getDocumentsByExaminee(string $examineeId): array
    {
        $allDocs = ExamineeDocument::where('examinee_id', $examineeId)->get();

        $singleDocs = [];
        $laborLetters = [];

        foreach ($allDocs as $doc) {
            if ($doc->document_type === 'labor_letters') {
                $laborLetters[] = $doc;
            } else {
                $singleDocs[$doc->document_type] = $doc;
            }
        }

        return [
            'singles'       => $singleDocs,
            'labor_letters' => $laborLetters,
        ];
    }

    public function getReferencesByExaminee(string $examineeId)
    {
        return ExamineeReference::where('examinee_id', $examineeId)
            ->orderBy('created_at', 'asc')
            ->get();
    }

    public function syncReferences(Examinee $examinee, array $references)
    {
        return DB::transaction(function () use ($examinee, $references) {
            $examinee->references()->forceDelete();

            foreach ($references as $ref) {
                $examinee->references()->create([
                    'full_name'    => $ref['full_name'],
                    'relationship' => $ref['relationship'],
                    'phone'        => $ref['phone'],
                    'years_known'  => $ref['years_known'] ?? null,
                    'occupation'   => $ref['occupation'] ?? null,
                    'status'       => 'pending',
                ]);
            }

            return $examinee->fresh(['references'])->references;
        });
    }

    public function getDossiersForReview(string $role)
    {
        $relations = [
            'client:id,company_name,trade_name,rfc,contact_email',
        ];

        if (in_array($role, ['admin', 'social_work'], true)) {
            $relations = array_merge($relations, [
                'documents',
                'references',
            ]);
        }

        if (in_array($role, ['admin', 'psychology'], true)) {
            $relations[] = 'psychometricTests.psychometricTest';
        }

        $query = Examinee::with($relations);

        if (in_array($role, ['admin', 'social_work'], true)) {
            $query->withCount([
                'psychometricTests as uploaded_active_psychometrics_count' => function ($query) {
                    $query->whereNotNull('file_path')
                        ->where('file_path', '!=', '')
                        ->whereHas('psychometricTest', function ($test) {
                            $test->where('is_active', true);
                        });
                },
            ]);
        }

        $dossiers = $query
            ->orderBy('created_at', 'desc')
            ->get();

        if (in_array($role, ['admin', 'social_work'], true)) {
            $activeTestsCount = PsychometricTest::where('is_active', true)->count();

            foreach ($dossiers as $dossier) {
                $hasMissingDocs = $dossier->documents->count() < 15
                    || $dossier->references->count() < 3;

                $hasMissingTests = $dossier->uploaded_active_psychometrics_count
                    < $activeTestsCount;

                $dossier->setAttribute(
                    'needs_dossier_reminder',
                    $hasMissingDocs || $hasMissingTests
                );

                unset($dossier->uploaded_active_psychometrics_count);
            }
        }

        return $dossiers;
    }
}
