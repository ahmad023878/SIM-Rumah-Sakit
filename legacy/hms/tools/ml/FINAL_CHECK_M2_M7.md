# Final candidate audit — M2–M7

## Scope and preservation
- Source package: `legacy(20261128-083355).zip`.
- SQL audit source: `hms(6).sql` (437,348 bytes, MariaDB 10.4 dump).
- Revisions in this candidate are intentionally limited to M3 audit consistency and stale model artifact cleanup in Python. Existing M2, M4, M5, M6, M7 code and other application modules are preserved.
- No clinical rows or database schema are changed by M3 extraction/training.

## M3 eligibility rule
Target = `completed_at - served_at`. Eligible records must have both timestamps, positive ordering, duration >= 60 seconds and <= 24 hours. The audit card's valid count is aligned with this rule.

## Training safeguards
- Training requires at least 20 eligible observations.
- Under the threshold, profiling/status is written as `insufficient_data`, and stale fitted model/artifact/prediction/chart outputs are deleted so M5/M6 cannot silently use an old fitted model.
- At sufficient data, benchmark models are Linear Regression, Random Forest, and AdaBoost Regression. Best benchmark is based on held-out MAE; AdaBoost is not presumed to win.
- M5/M6 only display predictions when the M3 status and model artifact are both ready.

## Static checks completed
- PHP syntax check: M2 queue-waiting-time, M3, M5, M6, M7 passed (`php -l`).
- Python bytecode syntax check: M3 training and prediction scripts passed.
- M3 training script executed against the included dataset: returned `insufficient_data` with 3 valid rows; no fabricated metrics or fitted artifact.
- SQL schema inspection confirmed the M3/M6/M7 referenced operational tables and key columns exist in the supplied dump: `hms_patient_visits`, `hms_doctor_schedules`, `hms_master_poli`, `hms_workflow_events`, `hms_audit_events`, `hms_scheduling_evaluation`.

## Not yet verified
- Live XAMPP/Apache execution and PHP-to-Python process permissions on the user's machine.
- Actual database query execution against a running MySQL/MariaDB server (the supplied SQL was inspected statically; no live server is attached here).
- Clinical timestamps are not repaired or synthesized. The current dataset is too small for model training.

## Recommended XAMPP smoke test
1. Back up the installed folder and database.
2. Extract the package to a separate test folder first; do not overwrite production installation initially.
3. Open Admin > M3 and run the selected date range. Confirm the dataset/profile is refreshed and `insufficient_data` is shown honestly.
4. Open M5 and M6; confirm no recommendations are presented while the model is unavailable.
5. Open M7; confirm arm outcomes are only shown for explicit experiment assignments.
6. Test a new outpatient flow with real timestamp events: call, start-service, complete. Avoid manually editing timestamp fields.
