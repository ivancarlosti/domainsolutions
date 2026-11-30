<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

/**
 * Builds the XCP envelope that OpenSRS signs.
 *
 * The signature covers the bytes actually POSTed, so there is no canonical
 * serialization: a client may post a compact single-line envelope or a
 * pretty-printed one, and both are valid as long as `X-Signature` covers the
 * bytes of that same request. `compact()` is what the adapter sends;
 * `pretty()` reproduces the layout shipped by common reference clients
 * (single-quoted declaration/DOCTYPE, `standalone='no'`, two-space indent) and
 * exists so a signature from such a client can be reproduced byte for byte.
 */
final class OpenSrsEnvelope
{
    /**
     * @param array<string, scalar> $attributes
     */
    public static function compact(string $action, array $attributes): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' .
            '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">' .
            '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>' .
            '<item key="protocol">XCP</item>' .
            '<item key="action">' . self::escape($action) . '</item>' .
            '<item key="object">DOMAIN</item>' .
            '<item key="attributes"><dt_assoc>';
        foreach ($attributes as $key => $value) {
            $xml .= self::item((string) $key, (string) $value);
        }

        return $xml . '</dt_assoc></item></dt_assoc></data_block></body></OPS_envelope>';
    }

    /**
     * @param array<string, scalar> $attributes
     */
    public static function pretty(string $action, array $attributes): string
    {
        $lines = [
            "<?xml version='1.0' encoding='UTF-8' standalone='no'?>",
            "<!DOCTYPE OPS_envelope SYSTEM 'ops.dtd'>",
            '<OPS_envelope>',
            '  <header>',
            '    <version>0.9</version>',
            '  </header>',
            '  <body>',
            '    <data_block>',
            '      <dt_assoc>',
            '        ' . self::item('protocol', 'XCP'),
            '        ' . self::item('action', $action),
            '        ' . self::item('object', 'DOMAIN'),
            '        <item key="attributes">',
            '          <dt_assoc>',
        ];
        foreach ($attributes as $key => $value) {
            $lines[] = '            ' . self::item((string) $key, (string) $value);
        }
        $lines[] = '          </dt_assoc>';
        $lines[] = '        </item>';
        $lines[] = '      </dt_assoc>';
        $lines[] = '    </data_block>';
        $lines[] = '  </body>';
        $lines[] = '</OPS_envelope>';

        return implode("\n", $lines);
    }

    private static function item(string $key, string $value): string
    {
        return '<item key="' . self::escape($key) . '">' . self::escape($value) . '</item>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);
    }
}
