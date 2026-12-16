import { useState } from "react";
import { Field } from "../../forms/fields.jsx";
import { estimate, rangeText } from "../../lib/estimate.js";
import { adminRequest, errorText, useAdminData } from "../api.js";
import { LoadState, Notice, PageHeader, Section, Toggle } from "../ui.jsx";

const LISTS = [
  { key: "kinds", title: "Art der Website", description: "Grundpreis einmalig, mit den enthaltenen Seiten." },
  { key: "features", title: "Funktionen", description: "Aufpreis einmalig je Funktion." },
  { key: "maintenance", title: "Wartung", description: "Preis im Monat; 0 bis 0 heißt keine Wartung." },
];

function number(value) {
  const parsed = Number.parseInt(value, 10);
  return Number.isFinite(parsed) ? parsed : 0;
}

function PriceInputs({ label, value, onChange }) {
  return (
    <div className="grid grid-cols-2 gap-3">
      <Field label={`${label}: von €`} type="number" inputMode="numeric" min={0} max={1000000} value={value.min}
        onChange={(event) => onChange({ ...value, min: number(event.target.value) })} />
      <Field label="bis €" type="number" inputMode="numeric" min={0} max={1000000} value={value.max}
        onChange={(event) => onChange({ ...value, max: number(event.target.value) })} />
    </div>
  );
}

function OptionRow({ item, onChange }) {
  return (
    <div className="grid gap-3 border-t border-line-soft pt-4 first:border-t-0 first:pt-0 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_260px]">
      <Field label="Bezeichnung" maxLength={80} required value={item.label}
        onChange={(event) => onChange({ ...item, label: event.target.value })} />
      <Field label="Erklärung" hint="(optional)" maxLength={200} value={item.hint}
        onChange={(event) => onChange({ ...item, hint: event.target.value })} />
      <PriceInputs label={item.label || item.key} value={item} onChange={(range) => onChange({ ...item, ...range })} />
    </div>
  );
}

function EstimatorForm({ initial }) {
  const [form, setForm] = useState(initial);
  const [confirmed, setConfirmed] = useState(initial.confirmed);
  const [state, setState] = useState({ busy: false, error: "", done: "" });
  const set = (change) => setForm((current) => ({ ...current, ...change }));
  const setItem = (list, index) => (item) => setForm((current) => ({
    ...current, [list]: current[list].map((old, position) => (position === index ? item : old)),
  }));
  const sample = estimate(form, { kind: form.kinds[1]?.key, pages: 5, features: form.features.slice(0, 2).map((item) => item.key),
    maintenance: form.maintenance[1]?.key });

  const save = async (event) => {
    event.preventDefault();
    setState({ busy: true, error: "", done: "" });
    try {
      // updated_at goes along and is ignored by the server.
      const saved = await adminRequest("PUT", "/admin/website-estimate", form);
      setForm(saved);
      setConfirmed(saved.confirmed);
      setState({ busy: false, error: "", done: saved.enabled
        ? "Gespeichert. Der Kosten-Schätzer ist auf der Website zu sehen."
        : "Gespeichert. Der Kosten-Schätzer ist auf der Website ausgeblendet." });
    } catch (error) {
      setState({ busy: false, error: errorText(error), done: "" });
    }
  };

  return (
    <form onSubmit={save} className="flex flex-col gap-5">
      {!confirmed && (
        <Notice tone="warning">
          Platzhalter: Diese Preise sind Beispielwerte und noch nicht geprüft. Solange das so ist, bleibt der
          Kosten-Schätzer auf der Website ausgeblendet.
        </Notice>
      )}
      <Section title="Sichtbarkeit" description="Auf der Startseite als Abschnitt „Was kostet meine Website?“, deutlich als unverbindlich gekennzeichnet.">
        <label className="flex items-start gap-3 text-[15px] font-semibold">
          <input type="checkbox" checked={form.confirmed}
            onChange={(event) => set({ confirmed: event.target.checked, ...(event.target.checked ? {} : { enabled: false }) })}
            className="mt-0.5 h-5 w-5 shrink-0 accent-[var(--c-ink)]" />
          <span>
            Die Preise sind geprüft und dürfen öffentlich erscheinen.
            <span className="block font-normal text-muted">Ohne dieses Häkchen lässt sich der Schätzer nicht einschalten.</span>
          </span>
        </label>
        <Toggle checked={form.enabled} disabled={!form.confirmed} onChange={(enabled) => set({ enabled })}
          label="Kosten-Schätzer auf der Website zeigen" />
      </Section>
      {LISTS.map((list) => (
        <Section key={list.key} title={list.title} description={list.description}>
          {form[list.key].map((item, index) => (
            <OptionRow key={item.key} item={item} onChange={setItem(list.key, index)} />
          ))}
        </Section>
      ))}
      <Section title="Seiten" description="Wie viele Seiten im Grundpreis enthalten sind und was jede weitere kostet.">
        <div className="grid gap-3 md:grid-cols-[200px_260px]">
          <Field label="Enthaltene Seiten" type="number" inputMode="numeric" min={1} max={50} value={form.included_pages}
            onChange={(event) => set({ included_pages: number(event.target.value) })} />
          <PriceInputs label="Jede weitere Seite" value={form.page} onChange={(page) => set({ page })} />
        </div>
      </Section>
      {sample && (
        <Notice tone="info">
          Beispiel: {form.kinds[1]?.label} mit 5 Seiten, {form.features.slice(0, 2).map((item) => item.label).join(" und ")},
          {" "}{form.maintenance[1]?.label}: {rangeText(sample.once)} einmalig, {rangeText(sample.monthly, " im Monat")}.
        </Notice>
      )}
      <Notice tone="success">{state.done}</Notice>
      <Notice tone="error">{state.error}</Notice>
      <div className="flex flex-wrap gap-3">
        <button type="submit" disabled={state.busy} className="btn-primary">{state.busy ? "Wird gespeichert …" : "Speichern"}</button>
        {form.enabled && <a href="/#website-kosten" target="_blank" rel="noopener noreferrer" className="btn-outline">Auf der Website ansehen ↗</a>}
      </div>
    </form>
  );
}

/** The price ranges of "Was kostet meine Website?" (#200). */
export default function WebsiteEstimate() {
  const state = useAdminData("/admin/website-estimate");
  return (
    <>
      <PageHeader title="Website-Kosten"
        description="Preisspannen für den Kosten-Schätzer. Besucher sehen nur eine unverbindliche Spanne; eine Anfrage daraus landet mit der Auswahl als Ticket in Dolibarr." />
      <LoadState state={state}>{(data) => <EstimatorForm key={data.updated_at || "neu"} initial={data} />}</LoadState>
    </>
  );
}
