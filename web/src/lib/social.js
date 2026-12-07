// The profiles of the company (#192): the social networks from Dolibarr's
// company data and the Google profile from Admin -> Technik, the same source
// as `sameAs` in backend/app/website.py. Only https addresses, never a second
// field to maintain.
export const NETWORKS = [
  ["instagram", "Instagram"],
  ["facebook", "Facebook"],
  ["linkedin", "LinkedIn"],
];

const safe = (value) => {
  if (typeof value !== "string") return "";
  const text = value.trim();
  try {
    return new URL(text).protocol === "https:" && text.startsWith("https://") ? text : "";
  } catch {
    return "";
  }
};

export function socialLinks(company, settings) {
  const networks = company?.socialnetworks && typeof company.socialnetworks === "object" ? company.socialnetworks : {};
  const links = NETWORKS.map(([key, label]) => ({ key, label, href: safe(networks[key]) }));
  links.push({ key: "google", label: "Google", href: safe(settings?.google_review_url) });
  return links.filter((link) => link.href);
}
