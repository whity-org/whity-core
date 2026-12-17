- **Audit log export as NDJSON.** `GET /api/audit-logs/export?format=ndjson`
  returns the same rows, filters and limits as the CSV, one JSON object per
  line with the metadata as an object, for loading into log tools. Any other
  format is refused with 422 (WHIT-230).
