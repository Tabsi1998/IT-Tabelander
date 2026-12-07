import { useSite } from "../lib/site.jsx";
import { socialLinks } from "../lib/social.js";
import { FacebookIcon, GoogleIcon, InstagramIcon, LinkedInIcon } from "./Icons.jsx";

const ICONS = { instagram: InstagramIcon, facebook: FacebookIcon, linkedin: LinkedInIcon, google: GoogleIcon };

/** Small icon links to the company's profiles; without any, nothing at all (#192). */
export default function SocialLinks({ className = "" }) {
  const { company, settings } = useSite();
  const name = company?.name || "IT-Tabelander";
  const links = socialLinks(company, settings);
  if (!links.length) return null;
  return (
    <ul aria-label={`${name} im Netz`} className={`m-0 flex list-none flex-wrap gap-1 p-0 ${className}`}>
      {links.map(({ key, label, href }) => {
        const Icon = ICONS[key];
        return (
          <li key={key}>
            <a href={href} target="_blank" rel="noopener noreferrer" aria-label={`${name} auf ${label}`} title={label}
              className="flex h-11 w-11 items-center justify-center rounded-[10px] border border-navy-line text-on-navy-muted no-underline hover:border-on-navy-muted hover:text-on-navy">
              <Icon size={20} />
            </a>
          </li>
        );
      })}
    </ul>
  );
}
