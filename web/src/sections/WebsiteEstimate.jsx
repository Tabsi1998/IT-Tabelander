import { useId, useState } from "react";
import { ArrowRight } from "../components/Icons.jsx";
import { Consent, Field, FormError, Honeypot, explain } from "../forms/fields.jsx";
import { postJson, requestId } from "../lib/api.js";
import { estimate, rangeText } from "../lib/estimate.js";
import { useSite } from "../lib/site.jsx";

const DISCLAIMER = "Unverbindliche Schätzung, kein Angebot. Den genauen Preis bekommst du nach einem kurzen Gespräch als schriftliches Angebot.";

function OptionCard({ type, name, checked, onChange, label, hint, price }) {
  return (
    <label className={`flex min-h-[64px] cursor-pointer items-start gap-3 rounded-xl border-2 p-4 ${checked ? "border-ink bg-chip" : "border-line bg-surface"}`}>
      <input type={type} name={name} checked={checked} onChange={onChange} className="mt-1 h-5 w-5 shrink-0 accent-[var(--c-ink)]" />
      <span className="flex min-w-0 flex-col gap-0.5">
        <span className="font-display text-[17px] font-bold">{label}</span>
        {hint && <span className="text-sm text-muted">{hint}</span>}
        {price && <span className="text-sm text-body">{price}</span>}
      </span>
    </label>
  );
}

function Group({ legend, children, className = "" }) {
  return (
    <fieldset className="m-0 flex min-w-0 flex-col gap-3 border-0 p-0">
      <legend className="mb-3 p-0 font-display text-lg font-bold">{legend}</legend>
      <div className={`grid gap-3 ${className}`}>{children}</div>
    </fieldset>
  );
}

function Request({ answers, onBack }) {
  const { settings } = useSite();
  const [form, setForm] = useState({ name: "", email: "", phone: "", message: "", honeypot: "" });
  const [consent, setConsent] = useState(false);
  const [id] = useState(() => requestId("website"));
  const [state, setState] = useState({ sending: false, error: "", done: null });
  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }));

  const submit = async (event) => {
    event.preventDefault();
    setState({ sending: true, error: "", done: null });
    const message = form.message.trim();
    try {
      const answer = await postJson("/inquiries", {
        request_id: id, request_type: "website", source: "website-kosten",
        description: message.length >= 10 ? message : `Anfrage aus dem Kosten-Schätzer. ${message}`.trim(),
        website: answers,
        contact: { name: form.name.trim(), email: form.email.trim(), phone: form.phone.trim(), preferred_contact: "email" },
        consent, honeypot: form.honeypot,
      });
      setState({ sending: false, error: "", done: answer });
    } catch (error) {
      setState({ sending: false, error: explain(error), done: null });
    }
  };

  if (state.done) {
    return (
      <div className="flex flex-col gap-3" role="status">
        <h3 className="m-0 text-2xl font-bold">Danke, deine Anfrage ist da.</h3>
        <p className="m-0 text-[17px] leading-normal text-body">
          Du bekommst gleich eine Bestätigung per E-Mail und ich melde mich für ein kurzes Gespräch.
          {settings.portal_enabled && " Den Stand siehst du auch im Kundenbereich."}
          {" "}Deine Nummer: <b className="font-display">{state.done.ref}</b>
        </p>
      </div>
    );
  }

  return (
    <form onSubmit={submit} className="relative flex flex-col gap-4">
      <h3 className="m-0 text-[22px] font-bold">Daraus eine Anfrage machen</h3>
      <p className="m-0 text-base text-body">Deine Auswahl und die Schätzung kommen mit. Ich melde mich und wir klären die Details.</p>
      <div className="grid gap-4 md:grid-cols-2">
        <Field label="Name" autoComplete="name" required minLength={2} maxLength={128} value={form.name} onChange={set("name")} />
        <Field label="E-Mail" type="email" autoComplete="email" required value={form.email} onChange={set("email")} />
      </div>
      <Field label="Telefon" hint="(optional)" type="tel" autoComplete="tel" maxLength={40} value={form.phone} onChange={set("phone")} />
      <Field label="Was ist dir noch wichtig?" hint="(optional)" as="textarea" rows={4} maxLength={5000}
        placeholder="z. B. Es gibt schon eine alte Website, Logo ist vorhanden, Start im Frühjahr."
        value={form.message} onChange={set("message")} />
      <Honeypot value={form.honeypot} onChange={(value) => setForm((current) => ({ ...current, honeypot: value }))} />
      <Consent checked={consent} onChange={setConsent}>
        Meine Angaben dürfen zur Bearbeitung dieser Anfrage verwendet werden. Details in der{" "}
        <a href="/rechtliches/datenschutz" className="underline">Datenschutzerklärung</a>.
      </Consent>
      <FormError message={state.error} />
      <div className="flex flex-col-reverse gap-3 sm:flex-row">
        <button type="button" onClick={onBack} className="btn-outline min-h-[52px] border-line px-5 text-base">Zurück zur Auswahl</button>
        <button type="submit" disabled={state.sending} className="btn-primary min-h-[52px] px-6 text-[17px] disabled:opacity-60 sm:ml-auto">
          {state.sending ? "Wird gesendet …" : "Anfrage senden"}
        </button>
      </div>
    </form>
  );
}

/** "Was kostet meine Website?" (#200): a few questions, a non-binding range,
 *  and on request an inquiry. Hidden until the owner switched it on with
 *  confirmed prices. */
export default function WebsiteEstimate({ config }) {
  const pagesId = useId();
  const [answers, setAnswers] = useState(null);
  const [asking, setAsking] = useState(false);
  const current = answers || (config?.enabled ? {
    kind: config.kinds[0]?.key, pages: config.included_pages, features: [], maintenance: config.maintenance[0]?.key,
  } : null);
  const result = current ? estimate(config, current) : null;
  if (!config?.enabled || !result) return null;

  const update = (change) => setAnswers({ ...current, ...change });
  const toggleFeature = (key) => update({
    features: current.features.includes(key) ? current.features.filter((item) => item !== key) : [...current.features, key],
  });
  const plus = (item, suffix = "") => (item.max ? `+ ${rangeText(item, suffix)}` : "");

  return (
    <section id="website-kosten" aria-labelledby="website-kosten-title">
      <div className="mx-auto flex max-w-page flex-col gap-5 px-5 py-12 md:gap-7 md:px-6 md:py-24">
        <div className="flex flex-col gap-2 md:gap-3">
          <div className="kicker">Kosten-Schätzer</div>
          <h2 id="website-kosten-title" className="m-0 text-[30px] font-bold md:text-[44px]">Was kostet meine Website?</h2>
          <p className="m-0 max-w-[44em] text-[17px] leading-normal text-body md:text-lg">
            Ein paar Fragen, und du siehst eine grobe Preisspanne. Unverbindlich und ohne Anmeldung.
          </p>
        </div>
        <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px] lg:gap-8">
          <div className="card flex min-w-0 flex-col gap-7 p-5 md:p-8">
            {asking ? <Request answers={current} onBack={() => setAsking(false)} /> : (
              <>
                <Group legend="Welche Art von Website?" className="sm:grid-cols-3">
                  {config.kinds.map((item) => (
                    <OptionCard key={item.key} type="radio" name="website-art" checked={current.kind === item.key}
                      onChange={() => update({ kind: item.key })} label={item.label} hint={item.hint} />
                  ))}
                </Group>
                <div className="flex flex-col gap-3">
                  <label htmlFor={pagesId} className="flex items-baseline justify-between gap-3 font-display text-lg font-bold">
                    Wie viele Seiten?
                    <span className="font-sans text-[17px] font-semibold" aria-hidden="true">{current.pages}</span>
                  </label>
                  <input id={pagesId} type="range" min={1} max={config.max_pages} value={current.pages}
                    aria-valuetext={`${current.pages} ${current.pages === 1 ? "Seite" : "Seiten"}`}
                    onChange={(event) => update({ pages: Number(event.target.value) })} className="w-full accent-[var(--c-ink)]" />
                  <p className="m-0 text-sm text-muted">
                    {config.included_pages === 1 ? "Eine Seite ist dabei" : `${config.included_pages} Seiten sind dabei`},
                    jede weitere {rangeText(config.page)}. Zum Beispiel Start, Leistungen, Über uns, Kontakt.
                  </p>
                </div>
                <Group legend="Welche Funktionen?" className="sm:grid-cols-2">
                  {config.features.map((item) => (
                    <OptionCard key={item.key} type="checkbox" name="website-funktionen" checked={current.features.includes(item.key)}
                      onChange={() => toggleFeature(item.key)} label={item.label} hint={item.hint} price={plus(item)} />
                  ))}
                </Group>
                <Group legend="Wartung danach?" className="sm:grid-cols-3">
                  {config.maintenance.map((item) => (
                    <OptionCard key={item.key} type="radio" name="website-wartung" checked={current.maintenance === item.key}
                      onChange={() => update({ maintenance: item.key })} label={item.label} hint={item.hint}
                      price={item.max ? rangeText(item, " im Monat") : ""} />
                  ))}
                </Group>
              </>
            )}
          </div>
          <aside aria-labelledby="website-kosten-ergebnis" className="flex flex-col gap-4 rounded-2xl bg-navy p-6 text-on-navy md:p-7 lg:sticky lg:top-24">
            <h3 id="website-kosten-ergebnis" className="m-0 text-lg font-bold">Deine Schätzung</h3>
            <div aria-live="polite" className="flex flex-col gap-4">
              <div>
                <div className="text-[15px] text-on-navy-muted">Einmalig</div>
                <div className="font-display text-[28px] font-bold leading-tight">{rangeText(result.once)}</div>
              </div>
              <div>
                <div className="text-[15px] text-on-navy-muted">Wartung</div>
                <div className="font-display text-xl font-bold">{result.monthly.max ? rangeText(result.monthly, " im Monat") : "keine"}</div>
              </div>
            </div>
            <p className="m-0 border-t border-navy-line pt-4 text-[15px] leading-normal text-on-navy-muted">{DISCLAIMER}</p>
            {!asking && (
              <button type="button" onClick={() => setAsking(true)} className="btn-primary min-h-[52px] text-base">
                Daraus eine Anfrage machen <ArrowRight />
              </button>
            )}
          </aside>
        </div>
      </div>
    </section>
  );
}
