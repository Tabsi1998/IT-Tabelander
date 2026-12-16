// "Referenzen" (#198): own projects, each as task, solution and result.
// Only what can be checked: a running site, a store entry or a public repository.
export const REFERENCES = [
  {
    key: "lionsquad",
    name: "THE LION SQUAD",
    kind: "Vereinsplattform mit App",
    image: { src: "/assets/img/referenzen/lionsquad.webp", alt: "Startseite von lionsquad.at" },
    task: "Ein Gaming- und eSports-Verein aus Tirol wollte Turniere, Mitglieder und Termine an einem Ort haben, statt verteilt über Listen und Chats.",
    solution: "Eine selbst gehostete Plattform: öffentliche Website, Mitgliederbereich, Turniere mit Live-Turnierbaum und eine Android-App.",
    result: "Läuft auf lionsquad.at, die LionsAPP gibt es bei Google Play.",
    link: { href: "https://lionsquad.at", label: "lionsquad.at ansehen" },
  },
  {
    key: "omnifm",
    name: "OmniFM",
    kind: "Radio für Discord",
    image: { src: "/assets/img/referenzen/omnifm.webp", alt: "Logo von OmniFM, 24/7 Radio for Discord" },
    task: "Radio rund um die Uhr in Discord-Sprachkanälen, ohne dass jemand einen Musikbot von Hand bedienen muss.",
    solution: "Ein Discord-Bot mit Web-Dashboard: Server-Admins wählen Sender, Rollen und Rechte, der Bot spielt durchgehend.",
    result: "Website, Dashboard und Bot sprechen neun Sprachen.",
    link: { href: "https://github.com/Tabsi1998/OmniFM", label: "OmniFM auf GitHub" },
  },
  {
    key: "auvc",
    name: "AUVC",
    kind: "Windows-App mit Discord-Bot",
    image: null,
    task: "Bei Among Us in Discord müssen Spieler je nach Spielphase stumm geschaltet oder verschoben werden. Von Hand gelingt das nie im richtigen Moment.",
    solution: "Eine Windows-App, die die Runde mitverfolgt und Discord automatisch steuert. Nur ein PC installiert etwas, der Bot steckt in der App.",
    result: "Öffentliche Beta, in Live-Runden mit vollen Lobbys getestet, frei unter MIT-Lizenz.",
    link: { href: "https://github.com/Tabsi1998/Among-Us-Voice-Controller-AUVC", label: "AUVC auf GitHub" },
  },
];
