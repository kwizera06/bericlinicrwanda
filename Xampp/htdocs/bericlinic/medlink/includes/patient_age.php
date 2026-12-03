<?php
// includes/patient_age.php — age as shown to staff (same rule as patAge() in header.php):
// under 1 month in days, under 1 year in months, then years; always with the date of birth.

function patient_age_text(?string $dob, ?string $on = null): string {
    $b = DateTime::createFromFormat('!Y-m-d', substr((string)$dob, 0, 10));
    if (!$b) return '';
    $now = new DateTime($on ?? 'today');
    if ($b > $now) return '';
    $d = $b->diff($now);
    [$n, $unit] = $d->y >= 1 ? [$d->y, 'yr'] : ($d->m >= 1 ? [$d->m, 'month'] : [$d->days, 'day']);
    return "$n $unit" . ($n === 1 ? '' : 's');
}

/** "8 months · DOB: 23/03/2026", or "—" when there is no valid date of birth. */
function patient_age(?string $dob): string {
    $age = patient_age_text($dob);
    return $age === '' ? '—' : $age . ' · DOB: ' . date('d/m/Y', strtotime(substr((string)$dob, 0, 10)));
}
