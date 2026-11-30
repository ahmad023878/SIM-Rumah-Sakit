# M2 Audit to M3 Candidate Data Quality

- Audit is read-only and does not alter or delete historical rows.
- M3 service-duration candidate records require outpatient visits marked SELESAI, timestamps served_at and completed_at present, chronological order, duration >= 60 seconds and <= 24 hours.
- M2 classifies completed visits outside these criteria as invalid/verification; durations under 60 seconds are not M3 candidates.
- Training pipeline requires at least 20 valid observations and does not invent scores when the dataset is too small.
- `served_at` is the real start-of-service timestamp captured at the transition to DILAYANI; `completed_at` is captured at the actual completion action after SOAP exists.
- The system does not artificially extend duration to force a positive target. If actions occur in the same stored second, the record remains excluded from M3 candidate data.
