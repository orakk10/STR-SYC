<?php
// core/DepEdTransmutation.php

class DepEdTransmutation {

    /**
     * DepEd Order No. 15, s. 2026 (SY 2026-2027 Adjusted Transmutation Table).
     * Shared across Matatag and Strengthened curricula for SY 2026-2027:
     * initial grades 70.00-100 map to 75-100; below 70.00 maps to 60-74.
     */
    private static array $transmutationTable = [
        '99.50' => 100, '98.32' => 99, '97.14' => 98, '95.96' => 97, '94.78' => 96,
        '93.60' => 95,  '92.42' => 94, '91.24' => 93, '90.06' => 92, '88.88' => 91,
        '87.70' => 90,  '86.52' => 89, '85.34' => 88, '84.16' => 87, '82.98' => 86,
        '81.80' => 85,  '80.62' => 84, '79.44' => 83, '78.26' => 82, '77.08' => 81,
        '75.90' => 80,  '74.72' => 79, '73.54' => 78, '72.36' => 77, '71.18' => 76,
        '70.00' => 75,  '65.34' => 74, '60.67' => 73, '56.01' => 72, '51.34' => 71,
        '46.68' => 70,  '42.01' => 69, '37.34' => 68, '32.68' => 67, '28.01' => 66,
        '23.34' => 65,  '18.68' => 64, '14.01' => 63,  '9.34' => 62,  '4.67' => 61,
         '0.00' => 60
    ];

    /**
     * Returns default component weights for 'matatag' or 'strengthened' curriculum.
     *
     * @return array{WW: float, PT: float, QA: float}
     */
    public static function getDefaultWeights(string $curriculum = 'strengthened'): array {
        $normalized = strtolower(trim($curriculum));

        if (str_contains($normalized, 'matatag') || str_contains($normalized, 'legacy')) {
            return ['WW' => 0.30, 'PT' => 0.50, 'QA' => 0.20];
        }

        return ['WW' => 0.20, 'PT' => 0.50, 'QA' => 0.30];
    }

    /**
     * Transmutes an initial score (0-100) to the SY 2026-2027 DepEd grade scale (60-100).
     */
    public static function transmute(float|int $initialGrade, string $curriculum = 'strengthened'): int {
        $score = round((float)$initialGrade, 2);

        foreach (self::$transmutationTable as $minInitial => $transmuted) {
            if ($score >= (float)$minInitial) {
                return $transmuted;
            }
        }

        return 60;
    }

    /**
     * Returns official DepEd verbal descriptor or code based on transmuted grade.
     */
    public static function getLetterGrade(int|float $transmutedGrade, bool $useShortCode = false): string {
        $grade = (int)$transmutedGrade;

        if ($grade >= 90) return 'O';   // Outstanding
        if ($grade >= 85) return 'VS';  // Very Satisfactory
        if ($grade >= 80) return 'S';   // Satisfactory
        if ($grade >= 75) return 'FS';  // Fairly Satisfactory

        return $useShortCode ? 'DNM' : 'Did Not Meet Expectations';
    }

    /**
     * Returns pass/fail remark status based on DepEd passing grade (75).
     */
    public static function getRemark(int|float $transmutedGrade): string {
        return ((int)$transmutedGrade >= 75) ? 'Passed' : 'Failed';
    }
}