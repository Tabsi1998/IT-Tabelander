// Small line icons from Design A; decorative, so hidden from screen readers.
const base = {
  fill: "none", stroke: "currentColor", strokeLinecap: "round", strokeLinejoin: "round", "aria-hidden": true,
};

export function ArrowRight({ size = 20 }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2.2" {...base}><path d="M5 12h14M13 6l6 6-6 6" /></svg>;
}

export function Check({ size = 20, className = "" }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2.4" className={className} {...base}><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>;
}

export function MenuIcon() {
  return <svg width="22" height="22" viewBox="0 0 24 24" strokeWidth="2.2" {...base}><path d="M4 7h16M4 12h16M4 17h16" /></svg>;
}

export function CloseIcon() {
  return <svg width="20" height="20" viewBox="0 0 24 24" strokeWidth="2.2" {...base}><path d="M6 6l12 12M18 6L6 18" /></svg>;
}

export function TraceUnderline() {
  // The circuit trace of the logo, under the headline.
  return (
    <svg viewBox="0 0 360 26" className="absolute -bottom-4 left-0 h-[18px] w-[85%] md:-bottom-[18px] md:h-[26px] md:w-[360px]" {...base}>
      <path d="M2 20 H200 L222 6 H330" stroke="var(--c-brand)" strokeWidth="5" />
      <circle cx="342" cy="6" r="9" stroke="var(--c-brand)" strokeWidth="5" />
    </svg>
  );
}

export function DownloadIcon({ size = 20 }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2.2" {...base}><path d="M12 4v11M7 10.5l5 5 5-5M5 20h14" /></svg>;
}

// The profiles of #192, drawn as line icons like the others.
export function InstagramIcon({ size = 20 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2" {...base}>
      <rect x="3.5" y="3.5" width="17" height="17" rx="5" /><circle cx="12" cy="12" r="4" /><path d="M17.2 6.8h.01" />
    </svg>
  );
}

export function FacebookIcon({ size = 20 }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2" {...base}><path d="M15.5 3.5h-2.2a3.8 3.8 0 0 0-3.8 3.8v13.2M7 10.5h8" /></svg>;
}

export function LinkedInIcon({ size = 20 }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2" {...base}>
      <rect x="3.5" y="3.5" width="17" height="17" rx="3" /><path d="M8 10.5V16.5M8 7.5h.01M12 16.5v-6M12 13a2.5 2.5 0 0 1 5 0v3.5" />
    </svg>
  );
}

export function GoogleIcon({ size = 20 }) {
  return <svg width={size} height={size} viewBox="0 0 24 24" strokeWidth="2.2" {...base}><path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3M19.5 12H12.5" /></svg>;
}
