import { render } from "@testing-library/react";
import SocialLinks from "../components/SocialLinks.jsx";
import { socialLinks } from "./social.js";

describe("social links (#192)", () => {
  it("take the networks from Dolibarr and the Google profile from the admin, in a fixed order", () => {
    const company = { socialnetworks: { linkedin: "https://www.linkedin.com/company/it-tabelander",
      instagram: "https://www.instagram.com/it.tabelander", facebook: "https://www.facebook.com/ittabelander" } };
    expect(socialLinks(company, { google_review_url: "https://g.page/r/abc/review" })).toEqual([
      { key: "instagram", label: "Instagram", href: "https://www.instagram.com/it.tabelander" },
      { key: "facebook", label: "Facebook", href: "https://www.facebook.com/ittabelander" },
      { key: "linkedin", label: "LinkedIn", href: "https://www.linkedin.com/company/it-tabelander" },
      { key: "google", label: "Google", href: "https://g.page/r/abc/review" },
    ]);
  });

  it("keep only https addresses and skip what is missing", () => {
    const company = { socialnetworks: { instagram: "it.tabelander", facebook: "http://facebook.com/x",
      linkedin: "javascript:alert(1)", youtube: "https://youtube.com/@x" } };
    expect(socialLinks(company, { google_review_url: "" })).toEqual([]);
    expect(socialLinks(null, {})).toEqual([]);
    expect(socialLinks({ socialnetworks: [] }, null)).toEqual([]);
    expect(socialLinks({}, { google_review_url: "https://g.page/r/x" }).map((link) => link.key)).toEqual(["google"]);
  });

  it("leave out the whole block without a link", () => {
    const { container } = render(<SocialLinks />);
    expect(container).toBeEmptyDOMElement();
  });
});
