# M2–M7 Acceptance Review — Latest HMS Package

## M6 SQL correction
- Fixed duplicate SQL clause construction in `admin/modules/m6-adaptive-scheduling.php`.
- The query now builds date/poli/doctor filters once, then appends `ORDER BY v.created_at` once.
- PHP syntax lint for M6 passes.
- Full project PHP lint: 137 PHP files checked, zero syntax errors.

## Static acceptance review (source-level only)
| Area | Status | Basis / limitation |
|---|---|---|
| M2 read-only audit | PASS (static) | Audit classifications and read-only query structure found; not yet exercised against live DB. |
| M3 dataset/model pipeline | PASS (static) | Dataset/model pipeline files exist; model metrics require actual valid data and live execution. |
| M4 Fuzzy Mamdani | PASS (static) | Module exists; runtime/parameter validation on live transactions remains pending. |
| M5 Hybrid DSS | PASS (static) | Module exists; depends on valid model and candidate operational data. |
| M6 Adaptive Scheduling | PASS (static, SQL bug fixed) | Source query repaired; runtime DB result and recommendations must be tested in XAMPP. |
| M7 Evaluation | CONDITIONAL | Source module exists; meaningful arm comparison requires explicit experiment assignments; cannot label historical visits as arms. |
| Live transaction integration | PENDING | Requires user-side XAMPP/database test and verification. |
| Genuine M3 training results | PENDING | No genuine metrics asserted; training depends on adequate eligible actual records. |

## Runtime acceptance checklist (mark only after performing in XAMPP)
- [ ] Open M2 for selected date; valid/invalid/process categories reconcile with query totals.
- [ ] M2 does not alter/delete source visits.
- [ ] Export M3 dataset; verify eligible rows and leakage exclusions.
- [ ] Run M3 training only with sufficient valid actual data; confirm benchmark metrics and best model are data-driven.
- [ ] M4 produces inference from operational variables and parameters/rules.
- [ ] M5 does not show fabricated predictions when M3 is unavailable.
- [ ] M6 opens without SQL exception; filters by date/poli/doctor; reads schedules and visits; no appointment table dependency; does not auto-move confirmed visits.
- [ ] M7 displays arm results only for explicit assignments; empty arms remain zero/empty, not inferred.
- [ ] Complete a real visit through check-in/call/served/SOAP/finish; confirm source timestamps and status.
- [ ] Revisit M2/M3/M4/M5/M6/M7 and record screenshots/results.

This document deliberately distinguishes static checks from live runtime acceptance.
