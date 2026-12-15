import { describe, expect, it } from "vitest";
import { estimate, rangeText } from "./estimate.js";

// The same placeholder prices and cases as backend/tests/test_website_estimate.py.
const CONFIG = {
  included_pages: 1,
  page: { min: 80, max: 150 },
  kinds: [{ key: "onepager", min: 500, max: 900 }, { key: "business", min: 1200, max: 2500 }, { key: "shop", min: 2500, max: 5000 }],
  features: [{ key: "blog", min: 200, max: 500 }, { key: "seo", min: 200, max: 500 }],
  maintenance: [{ key: "none", min: 0, max: 0 }, { key: "basic", min: 20, max: 40 }],
};

describe("estimate", () => {
  it("adds kind, extra pages and features", () => {
    expect(estimate(CONFIG, { kind: "business", pages: 5, features: ["blog", "seo"], maintenance: "basic" })).toEqual({
      once: { min: 1920, max: 4100 }, monthly: { min: 20, max: 40 },
    });
  });

  it("counts no extra page within the included ones", () => {
    expect(estimate(CONFIG, { kind: "onepager", pages: 1, features: [], maintenance: "none" }).once).toEqual({ min: 500, max: 900 });
  });

  it("gives nothing for an unknown option", () => {
    expect(estimate(CONFIG, { kind: "castle", pages: 1, features: [], maintenance: "none" })).toBeNull();
  });

  it("writes ranges in Austrian euros", () => {
    expect(rangeText({ min: 2660, max: 5300 })).toBe("2.660 € bis 5.300 €");
    expect(rangeText({ min: 30, max: 30 }, " im Monat")).toBe("30 € im Monat");
  });
});
