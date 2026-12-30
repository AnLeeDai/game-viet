import { glob, readFile } from 'node:fs/promises';
import { transform } from 'lightningcss';

const palette = 'resources/css/palette.css';
const defaultUtility =
    /(?:^|[\s:'"`!])(?:bg|text|border(?:-[trblxyse])?|divide|ring(?:-offset)?|outline|decoration|fill|stroke|from|via|to|accent|caret|placeholder|shadow)-(?:black|white|(?:slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|mauve|olive|mist|taupe)-\d{2,3})(?=$|[\s/'"`!,;])/;
const arbitraryValue = /\b(?:[a-z-]+-)?\[([^[\]\r\n]+)\]/g;
const rawColor =
    /#(?:[\da-f]{8}|[\da-f]{6}|[\da-f]{4}|[\da-f]{3})(?![\w-])|(?<![\w-])(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(/i;
const inlineColor =
    /\b(color|background(?:Color|Image)?|border\w*Color|outlineColor|accentColor|caretColor|textDecorationColor|(?:box|text)Shadow|fill|stroke)\s*[:=]\s*(['"`])([^'"`\r\n]+)\2/g;
const paletteDeclaration = /(?:^|[;{\n])\s*--(?:palette|color)-[\w*-]+\s*:/;

function hasCssColor(css, filename, inspectTokens = false) {
    let found = false;

    transform({
        filename,
        code: Buffer.from(css),
        visitor: {
            Color(color) {
                if (color.type !== 'currentcolor' && color.alpha !== 0) {
                    found = true;
                }
            },
            Token: inspectTokens
                ? {
                      ident(token) {
                          found ||= hasCssColor(
                              `a{color:${token.value}}`,
                              filename,
                          );
                      },
                  }
                : undefined,
        },
    });

    return found;
}

function hasInlineColor(source, filename) {
    for (const [, property, , value] of source.matchAll(inlineColor)) {
        const cssProperty = property.replace(
            /[A-Z]/g,
            (letter) => `-${letter.toLowerCase()}`,
        );
        if (
            rawColor.test(value) ||
            hasCssColor(`a{${cssProperty}:${value}}`, filename, true)
        ) {
            return true;
        }
    }

    for (const [, value] of source.matchAll(arbitraryValue)) {
        if (
            rawColor.test(value) ||
            (/^[a-z]+$/i.test(value) &&
                hasCssColor(`a{color:${value}}`, filename))
        ) {
            return true;
        }
    }

    return false;
}

const violations = [];

for await (const file of glob('resources/**/*.{css,js,jsx,ts,tsx,blade.php}', {
    exclude: [
        'resources/js/actions',
        'resources/js/routes',
        'resources/js/wayfinder',
    ],
})) {
    if (file === palette) {
        continue;
    }

    const source = await readFile(file, 'utf8');
    if (file.endsWith('.css')) {
        if (
            paletteDeclaration.test(source) ||
            defaultUtility.test(source) ||
            hasCssColor(source, file, true)
        ) {
            violations.push(file);
        }
        continue;
    }

    const styles = source.matchAll(
        /<style\b[^>]*>([\s\S]*?)<\/style>|\bstyle=(['"])(.*?)\2/gi,
    );
    const hasStyleColor = Array.from(styles).some(([, block, , attribute]) => {
        const css = (block ?? `a{${attribute}}`).replace(
            /\{\{[\s\S]*?\}\}|\{!![\s\S]*?!!\}/g,
            '',
        );
        return hasCssColor(css, file, true);
    });
    if (
        defaultUtility.test(source) ||
        hasInlineColor(source, file) ||
        hasStyleColor
    ) {
        violations.push(file);
    }
}

if (violations.length) {
    console.error(`Use the semantic colors from ${palette} in these files:`);
    console.error(violations.sort().join('\n'));
    process.exitCode = 1;
}
