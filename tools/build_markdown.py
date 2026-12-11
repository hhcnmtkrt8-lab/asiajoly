#!/usr/bin/env python3
"""Render Markdown twins of the English HTML pages.

Agents that send ``Accept: text/markdown`` are served these files by the
.htaccess rewrite, and they are linked from every page's ``<head>`` and from
llms.txt. Rendering from the committed HTML keeps the Markdown and the browser
view from drifting apart.

Run: python tools/build_markdown.py
"""
import html as htmllib
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
SITE = "https://asiajoly.com"
SKIP = {"404.html", "cart.html", "checkout.html", "success.html"}

AT_A_GLANCE = """## At a glance

- **Brand:** Asiajoly — calm, clean objects for cats and dogs.
- **Sells:** Spring fountains, Feast feeders, Still bowls and mats, Play toys, Care parts.
- **Prices:** 13 products from $18 to $229 USD. Full list: https://asiajoly.com/shop.md
- **Shipping:** free over $120 in the United States; 30-day trial.
- **Contact:** hello@asiajoly.com · https://asiajoly.com/contact.html
- **Key pages:** [Shop](https://asiajoly.com/shop.html) · [About](https://asiajoly.com/about.html) · [Technology](https://asiajoly.com/technology.html) · [Journal](https://asiajoly.com/journal.html) · [FAQ](https://asiajoly.com/faq.html) · [Wholesale](https://asiajoly.com/wholesale.html) · [Terms](https://asiajoly.com/terms.html) · [Privacy](https://asiajoly.com/privacy.html)
- **For agents:** [llms.txt](https://asiajoly.com/llms.txt) · [Markdown index](https://asiajoly.com/index.md) · [MCP server card](https://asiajoly.com/.well-known/mcp/server-card.json) · [MCP endpoint](https://asiajoly.com/mcp)
"""

TAG_RE = re.compile(r"(?s)<[^>]+>")


def clean(fragment: str) -> str:
    text = TAG_RE.sub("", fragment)
    text = htmllib.unescape(text)
    return re.sub(r"\s+", " ", text).strip()


def abs_url(href: str) -> str:
    href = htmllib.unescape(href.strip())
    if href.startswith(("http://", "https://", "mailto:", "tel:", "#")):
        return href
    if href.startswith("/"):
        return SITE + href
    return SITE + "/" + href.lstrip("./")


def convert(markup: str) -> str:
    body = markup

    # Keep a space between adjacent inline elements (e.g. </span><em>).
    body = body.replace("><", "> <")
    # The ticker is decorative and repeats the same four phrases; skip it.
    body = re.sub(r'(?is)<div class="ticker".*?</div>\s*</div>', " ", body)

    # Inline images before links so a linked image keeps its picture.
    body = re.sub(
        r'(?is)<img\b[^>]*?src="([^"]+)"[^>]*?alt="([^"]*)"[^>]*?>',
        lambda m: "![%s](%s)" % (m.group(2), abs_url(m.group(1))),
        body,
    )
    body = re.sub(
        r'(?is)<img\b[^>]*?alt="([^"]*)"[^>]*?src="([^"]+)"[^>]*?>',
        lambda m: "![%s](%s)" % (m.group(1), abs_url(m.group(2))),
        body,
    )
    body = re.sub(r"(?is)<img\b[^>]*?>", "", body)

    # Links.
    body = re.sub(
        r'(?is)<a\b[^>]*?href="([^"]+)"[^>]*?>(.*?)</a>',
        lambda m: "[%s](%s)" % (clean(m.group(2)), abs_url(m.group(1))),
        body,
    )

    # Headings.
    for level in range(1, 7):
        body = re.sub(
            r"(?is)<h%d\b[^>]*?>(.*?)</h%d>" % (level, level),
            lambda m, l=level: "\n\n%s %s\n\n" % ("#" * l, clean(m.group(1))),
            body,
        )

    # Lists, quotes and breaks.
    body = re.sub(r"(?is)<li\b[^>]*?>(.*?)</li>", lambda m: "\n- " + clean(m.group(1)), body)
    body = re.sub(r"(?is)<blockquote\b[^>]*?>(.*?)</blockquote>",
                  lambda m: "\n\n> " + clean(m.group(1)) + "\n\n", body)
    body = re.sub(r"(?is)<br\s*/?>", "\n", body)

    # Paragraph-ish containers.
    body = re.sub(r"(?is)<p\b[^>]*?>(.*?)</p>", lambda m: "\n\n" + clean(m.group(1)) + "\n\n", body)
    body = re.sub(r"(?is)<(div|section|article|header|footer|ul|ol|table|tr|nav)\b[^>]*?>", "\n\n", body)
    body = re.sub(r"(?i)</(div|section|article|header|footer|ul|ol|table|tr|nav)>", "\n\n", body)

    body = TAG_RE.sub(" ", body)
    body = htmllib.unescape(body)
    body = re.sub(r"[ \t]+\n", "\n", body)
    body = re.sub(r"\n{3,}", "\n\n", body)
    body = re.sub(r"(?m)^\s+", "", body)
    body = re.sub(r"\n\s*\n\s*", "\n\n", body)
    return body.strip()


def build(page: pathlib.Path) -> str:
    markup = page.read_text(encoding="utf-8")
    title_match = re.search(r"(?is)<title>(.*?)</title>", markup)
    desc_match = re.search(r'(?is)<meta name="description" content="([^"]*)"', markup)
    main = re.search(r"(?is)<main\b[^>]*?>(.*?)</main>", markup)
    content = convert(main.group(1) if main else markup)

    slug = "" if page.name == "index.html" else page.stem
    canonical = SITE + "/" + ("" if page.name == "index.html" else page.name)
    title = htmllib.unescape(title_match.group(1)).strip() if title_match else "Asiajoly"
    description = htmllib.unescape(desc_match.group(1)).strip() if desc_match else ""

    header = [
        "# " + title,
        "",
        "> Canonical: " + canonical,
        "> Markdown twin of the HTML page; generated from the same content.",
        "> Language: en",
    ]
    if description:
        header.append("> " + description)
    header.append("")
    lead = "\n".join(header)
    if page.name == "index.html":
        lead += "\n" + AT_A_GLANCE + "\n"
    return lead + "\n" + content + "\n"


def main() -> int:
    written = []
    for page in sorted(ROOT.glob("*.html")):
        if page.name in SKIP:
            continue
        target = ROOT / ("index.md" if page.name == "index.html" else page.stem + ".md")
        target.write_text(build(page), encoding="utf-8", newline="\n")
        written.append((target.name, len(target.read_text(encoding="utf-8"))))
    for name, size in written:
        print(f"wrote {name} ({size} chars)")
    print(f"{len(written)} Markdown twins")
    return 0


if __name__ == "__main__":
    sys.exit(main())
