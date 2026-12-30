// Pure helpers that turn the API `doctor` field (see DoctorReport) into render
// models for the dashboard "Health" view: a per-table grouped list for the panel
// and per-node severity badges. No DOM, no fetch. Structure only, the findings
// name tables and columns, never row data.

const EMPTY_SUMMARY = { error: 0, warning: 0, info: 0, total: 0 };
const SEVERITY_RANK = { error: 3, warning: 2, info: 1 };

// True only when a doctor payload is present and actually reports findings.
export function hasDoctor(doctor) {
  return !!(doctor && (doctor.summary?.total ?? 0) > 0);
}

// Counts of error / warning / info findings (plus their total).
export function doctorSummary(doctor) {
  if (!doctor || !doctor.summary) return { ...EMPTY_SUMMARY };
  const { error = 0, warning = 0, info = 0 } = doctor.summary;
  return { error, warning, info, total: error + warning + info };
}

// The highest severity present across all findings, or null when there are none.
export function worstSeverity(doctor) {
  let worst = null;
  for (const f of doctor?.findings ?? []) {
    if (worst === null || SEVERITY_RANK[f.severity] > SEVERITY_RANK[worst]) worst = f.severity;
  }
  return worst;
}

// Map of tableName -> { severity: worstForThatTable, count } for tinting diagram
// nodes. Tables with no findings are absent from the map.
export function tableBadges(doctor) {
  const map = new Map();
  for (const f of doctor?.findings ?? []) {
    const current = map.get(f.table);
    if (!current) {
      map.set(f.table, { severity: f.severity, count: 1 });
      continue;
    }
    current.count += 1;
    if (SEVERITY_RANK[f.severity] > SEVERITY_RANK[current.severity]) current.severity = f.severity;
  }
  return map;
}

// The worst severity for a single table, or 'none' when it has no findings.
export function tableSeverity(doctor, name) {
  return tableBadges(doctor).get(name)?.severity ?? 'none';
}

// Map of columnName -> { severity, findings } for one table, for marking the
// offending rows on the diagram. Only real columns of the table are keyed;
// findings with no column, or whose `column` is an index/constraint name rather
// than a column (so not in `columnNames`), are table-level and left out (they
// show as the node badge and in the panel).
export function columnMarkers(doctor, tableName, columnNames) {
  const columns = new Set(columnNames);
  const map = new Map();
  for (const f of doctor?.findings ?? []) {
    if (f.table !== tableName || f.column == null || !columns.has(f.column)) continue;
    const current = map.get(f.column);
    if (!current) {
      map.set(f.column, { severity: f.severity, findings: [f] });
      continue;
    }
    current.findings.push(f);
    if (SEVERITY_RANK[f.severity] > SEVERITY_RANK[current.severity]) current.severity = f.severity;
  }
  return map;
}

// Ordered per-table group model for the panel: [{ table, severity, findings }].
// Each table appears once, in the order its first finding does (the payload is
// already sorted by severity, then table, then code), and `severity` is the
// worst across that table's findings.
export function findingGroups(doctor) {
  const order = [];
  const groups = new Map();
  for (const f of doctor?.findings ?? []) {
    if (!groups.has(f.table)) {
      groups.set(f.table, { table: f.table, severity: f.severity, findings: [] });
      order.push(f.table);
    }
    const group = groups.get(f.table);
    group.findings.push(f);
    if (SEVERITY_RANK[f.severity] > SEVERITY_RANK[group.severity]) group.severity = f.severity;
  }
  return order.map((name) => groups.get(name));
}

// A note for the Health panel about the suppression file, or null when there is
// nothing to say. Accepted findings are left out of the list, so the panel says
// how many, and a malformed file means every finding is shown, so it says that
// too. The payload only carries these keys when a file was involved.
export function suppressionNote(doctor) {
  if (doctor?.suppressions_unreadable) {
    return { kind: 'unreadable', text: 'The suppression file could not be read, so every finding is shown. See the application log.' };
  }
  const accepted = doctor?.summary?.suppressed ?? 0;
  if (accepted === 0) return null;
  const subject = accepted === 1 ? '1 finding is' : `${accepted} findings are`;
  return { kind: 'accepted', text: `${subject} accepted in the suppression file and not listed here.` };
}
