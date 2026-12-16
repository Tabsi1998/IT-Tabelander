import { ArrowRight } from "../components/Icons.jsx";
import { REFERENCES } from "../content/references.js";

const PARTS = [["task", "Aufgabe"], ["solution", "Lösung"], ["result", "Ergebnis"]];

/** "Referenzen" (#198): own projects beyond the workshop, each with task,
 *  solution, result and a link to see it. */
export default function References({ items = REFERENCES }) {
  if (!items.length) return null;
  return (
    <section id="referenzen" aria-labelledby="referenzen-title">
      <div className="mx-auto flex max-w-page flex-col gap-5 px-5 py-10 md:gap-8 md:px-6 md:py-24">
        <div className="flex flex-col gap-2 md:flex-row md:items-end md:justify-between md:gap-10">
          <div className="flex flex-col gap-2 md:gap-3">
            <div className="kicker">Referenzen</div>
            <h2 id="referenzen-title" className="m-0 text-[30px] font-bold md:text-[44px]">Eigene Projekte</h2>
          </div>
          <p className="m-0 max-w-[30em] text-[17px] leading-normal text-body">
            Neben Reparaturen entwickle ich Software. Drei Projekte, die ich selbst gebaut habe.
          </p>
        </div>
        <ul className="m-0 grid list-none gap-4 p-0 md:gap-5 lg:grid-cols-3">
          {items.map((item) => (
            <li key={item.key} className="card flex flex-col overflow-hidden">
              {item.image
                ? <img src={item.image.src} alt={item.image.alt} width="800" height="320" loading="lazy"
                  className="block aspect-[5/2] h-auto w-full bg-navy object-cover" />
                : <div aria-hidden="true" className="flex aspect-[5/2] w-full items-center justify-center bg-navy font-display text-[34px] font-bold text-on-navy">{item.name}</div>}
              <div className="flex flex-1 flex-col gap-3 p-5 md:p-6">
                <div className="flex flex-col gap-0.5">
                  <h3 className="m-0 text-[22px] font-bold leading-tight">{item.name}</h3>
                  <span className="text-[15px] font-semibold text-link-hover">{item.kind}</span>
                </div>
                <dl className="m-0 flex flex-col gap-2.5">
                  {PARTS.map(([key, label]) => (
                    <div key={key} className="flex flex-col gap-0.5">
                      <dt className="text-[13px] font-bold uppercase tracking-[0.06em] text-muted">{label}</dt>
                      <dd className="m-0 text-base leading-normal text-body">{item[key]}</dd>
                    </div>
                  ))}
                </dl>
                {item.link && (
                  <a href={item.link.href} target="_blank" rel="noopener noreferrer"
                    className="mt-auto flex min-h-[44px] items-center gap-1.5 self-start pt-1 font-semibold">
                    {item.link.label}<ArrowRight size={18} />
                    <span className="sr-only"> (öffnet in neuem Tab)</span>
                  </a>
                )}
              </div>
            </li>
          ))}
        </ul>
      </div>
    </section>
  );
}
