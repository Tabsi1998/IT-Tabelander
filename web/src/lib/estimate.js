// The cost estimator (#200): the same rule as estimate() in
// backend/app/website_estimate.py. The server computes the range again for
// an inquiry; this one only shows it while the visitor picks.

export function estimate(config, answers) {
  const kind = config.kinds.find((item) => item.key === answers.kind);
  const plan = config.maintenance.find((item) => item.key === answers.maintenance);
  if (!kind || !plan) return null;
  const picked = config.features.filter((item) => answers.features.includes(item.key));
  const extraPages = Math.max(0, answers.pages - config.included_pages);
  const sum = (key) => picked.reduce((total, item) => total + item[key], 0);
  return {
    once: {
      min: kind.min + extraPages * config.page.min + sum("min"),
      max: kind.max + extraPages * config.page.max + sum("max"),
    },
    monthly: { min: plan.min, max: plan.max },
  };
}

/** "2.660 €": a dot between thousands, as in the ticket (Intl differs between browsers). */
export function euro(value) {
  return `${String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ".")} €`;
}

export function rangeText(price, suffix = "") {
  if (price.min === price.max) return `${euro(price.min)}${suffix}`;
  return `${euro(price.min)} bis ${euro(price.max)}${suffix}`;
}
