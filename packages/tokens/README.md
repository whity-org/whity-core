# @whity/tokens

Whity's design tokens: colours, type, spacing and corners, with the fonts and the logos.
Made from `src/design/tokens/base.json`; the files in `generated/` are never edited by hand.

```css
@import "tailwindcss";
@import "@whity/tokens/css";       /* the tokens and their Tailwind v4 names */
@import "@whity/tokens/base.css";  /* the border, ring and body reset */
@import "@whity/tokens/fonts.css"; /* the fonts, served from the package */
```

## Use your own brand colour

Changing `--primary` alone is not enough. The tints, the containers, the open page in the
menu, the first chart colour and the shadow under the main button are values of their own,
so they stay Whity's blue. Paste this **after** the imports and change the two values at the
top. Everything else follows from your colour, in light and in dark.

```css
:root {
  --my-colour: #0e7c66; /* your brand colour */
  --my-label: #ffffff;  /* text on it: #ffffff on a dark colour, #171717 on a light one */
}

:root,
.light {
  --primary: var(--my-colour);
  --brand: var(--my-colour);
  --chart-1: var(--my-colour);
  --primary-foreground: var(--my-label);
  --brand-foreground: var(--my-label);
  --ring: oklch(from var(--my-colour) min(l, 0.5) c h);
  --sidebar-ring: oklch(from var(--my-colour) min(l, 0.5) c h);
  --primary-tint: oklch(from var(--my-colour) 0.96 min(c, 0.03) h);
  --primary-tint-foreground: oklch(from var(--my-colour) min(l, 0.5) c h);
  --sidebar-primary: oklch(from var(--my-colour) 0.96 min(c, 0.03) h);
  --sidebar-primary-foreground: oklch(from var(--my-colour) min(l, 0.5) c h);
  --primary-container: oklch(from var(--my-colour) 0.9 min(c, 0.06) h);
  --on-primary-container: oklch(from var(--my-colour) 0.25 min(c, 0.1) h);
  --secondary-container: oklch(from var(--my-colour) 0.92 min(c, 0.05) h);
  --on-secondary-container: oklch(from var(--my-colour) 0.25 min(c, 0.05) h);
  --tertiary: oklch(from var(--my-colour) 0.5 min(c, 0.08) calc(h + 60));
  --tertiary-container: oklch(from var(--my-colour) 0.92 min(c, 0.05) calc(h + 60));
  --on-tertiary-container: oklch(from var(--my-colour) 0.25 min(c, 0.06) calc(h + 60));
  --plane-deep: oklch(from var(--my-colour) 0.3 min(c, 0.1) h);
  --plane-rest: -3px 3px 0 0 var(--primary);
  --plane-hover: -5px 5px 0 0 var(--primary);
  --plane-primary-rest: -3px 3px 0 0 var(--plane-deep);
  --plane-primary-hover: -5px 5px 0 0 var(--plane-deep);
}

.dark {
  --primary: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --brand: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --chart-1: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --primary-foreground: #171717;
  --brand-foreground: #171717;
  --ring: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --sidebar-ring: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --primary-tint: oklch(from var(--my-colour) 0.3 min(c, 0.06) h);
  --primary-tint-foreground: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --sidebar-primary: oklch(from var(--my-colour) 0.3 min(c, 0.06) h);
  --sidebar-primary-foreground: oklch(from var(--my-colour) 0.7 min(c, 0.15) h);
  --primary-container: oklch(from var(--my-colour) 0.32 min(c, 0.08) h);
  --on-primary-container: oklch(from var(--my-colour) 0.92 min(c, 0.04) h);
  --secondary-container: oklch(from var(--my-colour) 0.3 min(c, 0.05) h);
  --on-secondary-container: oklch(from var(--my-colour) 0.92 min(c, 0.05) h);
  --tertiary: oklch(from var(--my-colour) 0.75 min(c, 0.08) calc(h + 60));
  --tertiary-container: oklch(from var(--my-colour) 0.3 min(c, 0.06) calc(h + 60));
  --on-tertiary-container: oklch(from var(--my-colour) 0.92 min(c, 0.06) calc(h + 60));
  --plane-deep: oklch(from var(--my-colour) 0.42 min(c, 0.13) h);
  --plane-rest: -3px 3px 0 0 var(--primary);
  --plane-hover: -5px 5px 0 0 var(--primary);
  --plane-primary-rest: -3px 3px 0 0 var(--plane-deep);
  --plane-primary-hover: -5px 5px 0 0 var(--plane-deep);
}
```

- **Pick the label yourself.** CSS can't yet choose between white and near-black for you.
  Check the pair with a contrast checker: it needs 4.5:1. If neither reaches it, make your
  colour a little darker.
- On dark, your colour is made lighter so it can be read there. The label is always
  near-black.
- Text and focus rings in your colour are darkened when the colour is too light to read on
  white. Buttons keep your colour as it is.
- `--success`, `--warning`, `--error` and `--info` are left out on purpose: they mean the
  same thing in every brand.
- The block uses CSS relative colours (`oklch(from …)`), which every main browser has had
  since the second half of 2024. For older browsers, write the finished colours instead.
- If you set `--chart-1`, look at your charts once: it has to differ from `--chart-2` to
  `--chart-5`, which don't change.

In a Whity workspace you need none of this. Set the main colour in Branding, or use a skin,
and Whity derives the same tokens and checks that they can be read.
