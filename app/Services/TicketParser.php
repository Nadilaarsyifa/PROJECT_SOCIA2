<?php

namespace App\Services;

class TicketParser
{
    public function parse(string $rawMessage): array
    {
        $patterns = [
            'no_ticket' => '/^\s*\*{0,2}\s*Ticket\s*No\.?\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',

            'offense_id' => '/^\s*\*{0,2}\s*Offense\s*ID\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',

            'detection' => '/^\s*\*{0,2}\s*Detection\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',

            'risk_level' => '/^\s*\*{0,2}\s*(?:Tingkat Risiko|Risk Level)\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',

            'event_time' => '/^\s*\*{0,2}\s*(?:Tanggal\s*&\s*Waktu\s*Kejadian|Waktu\s*Kejadian|Event\s*Time)\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',

            'status' => '/^\s*\*{0,2}\s*Status\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im',
        ];

        $rawMessage = str_replace(
            ["\r\n", "\r"],
            "\n",
            $rawMessage
        );

        $data = [];

        // Ekstraksi informasi utama tiket.
        foreach ($patterns as $field => $pattern) {
            $data[$field] = null;

            if (preg_match($pattern, $rawMessage, $matches)) {
                $data[$field] = trim(
                    $matches[1],
                    " \t\n\r\0\x0B*"
                );
            }
        }

        // Pemetaan label entitas pada alert Magnus.
        $entityPatterns = [
            'Target Username' => [
                'entity_type' => 'username',
                'entity_role' => 'target',
            ],

            'Username' => [
                'entity_type' => 'username',
                'entity_role' => 'source',
            ],

            'Source IP' => [
                'entity_type' => 'ip',
                'entity_role' => 'source',
            ],

            'Destination IP' => [
                'entity_type' => 'ip',
                'entity_role' => 'destination',
            ],

            'Machine Identifier' => [
                'entity_type' => 'hostname',
                'entity_role' => 'machine',
            ],

            'Destination Port' => [
                'entity_type' => 'port',
                'entity_role' => 'destination',
            ],
        ];

        $data['entities'] = [];

        foreach ($entityPatterns as $label => $mapping) {
            $pattern = '/^\s*\*{0,2}\s*'
                . preg_quote($label, '/')
                . '\s*\*{0,2}\s*:\s*\*{0,2}\s*(.*?)\s*\*{0,2}\s*$/im';

            if (!preg_match_all($pattern, $rawMessage, $matches)) {
                continue;
            }

            foreach ($matches[1] as $value) {
                $value = trim($value, " \t\n\r\0\x0B*");

                if ($value === '') {
                    continue;
                }

                // Destination Port dapat berisi beberapa port.
                $values = $mapping['entity_type'] === 'port'
                    ? preg_split('/\s*,\s*/', $value)
                    : [$value];

                foreach ($values as $entityValue) {
                    $entityValue = trim($entityValue);

                    if ($entityValue === '') {
                        continue;
                    }

                    $data['entities'][] = [
                        'entity_type' => $mapping['entity_type'],
                        'entity_role' => $mapping['entity_role'],
                        'entity_value' => $entityValue,
                    ];
                }
            }
        }

        // Hindari entitas identik tersimpan berulang dalam satu tiket.
        $uniqueEntities = [];

        foreach ($data['entities'] as $entity) {
            $key = strtolower(
                $entity['entity_type'] . '|' .
                $entity['entity_role'] . '|' .
                $entity['entity_value']
            );

            $uniqueEntities[$key] = $entity;
        }

        $data['entities'] = array_values($uniqueEntities);

        return $data;
    }
}
