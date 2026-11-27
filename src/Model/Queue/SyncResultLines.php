<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Model\Queue;

/**
 * Group the error and notice lines of a sync request by message, for its result notification
 *
 * The same message for many items (overwrite disabled on the remote host...) becomes one line with the number of
 * items and their IDs, instead of one line per item.
 */
class SyncResultLines
{
    /**
     * Maximum number of groups (distinct messages) kept for a request
     */
    public const MAX_GROUPS = 20;

    /**
     * Maximum number of item IDs kept for a group
     */
    public const MAX_IDS = 20;

    /**
     * Item ID of a line: "ID 12: message", "Pull Page — ID: 12, Status: message", the lines of older versions
     * "Pull Block ID: 12 || Status: message", and the French lines "ID : 12, Statut : message"
     */
    private const LINE_PATTERN =
        '/^(?<prefix>.*?)\bID\s*:?\s*(?<id>\d+)\s*(?:\|\||,|:)\s*(?:(?i:Status|Statut)\s*:\s*)?(?<message>.*)$/su';

    /**
     * Add lines to the groups of a request
     *
     * @param array $groups groups returned by a previous call, or [] for a new request
     * @param string[] $lines
     * @param int $dropped number of lines not kept because of MAX_GROUPS, increased by the call
     * @return array
     */
    public function add(array $groups, array $lines, int &$dropped): array
    {
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }

            $id = null;
            $message = $line;
            if (preg_match(self::LINE_PATTERN, $line, $matches)) {
                $id = (int)$matches['id'];
                $message = trim($matches['prefix'] . $matches['message']);
            }

            if (!isset($groups[$message])) {
                if (count($groups) >= self::MAX_GROUPS) {
                    $dropped++;
                    continue;
                }
                $groups[$message] = ['message' => $message, 'line' => $line, 'count' => 0, 'ids' => []];
            }
            $groups[$message]['count']++;
            if ($id !== null && count($groups[$message]['ids']) < self::MAX_IDS) {
                $groups[$message]['ids'][] = $id;
            }
        }

        return $groups;
    }

    /**
     * Get the notification lines of the groups
     *
     * @param array $groups
     * @return string[]
     */
    public function render(array $groups): array
    {
        $lines = [];
        foreach ($groups as $group) {
            $count = (int)($group['count'] ?? 0);
            if ($count <= 1) {
                $lines[] = (string)($group['line'] ?? $group['message'] ?? '');
                continue;
            }

            $ids = array_map('intval', (array)($group['ids'] ?? []));
            $idList = implode(', ', $ids) . ($count > count($ids) ? ', ...' : '');
            $lines[] = $ids
                ? __('%1 (%2 items, IDs: %3)', (string)$group['message'], $count, $idList)->render()
                : __('%1 (%2 times)', (string)$group['message'], $count)->render();
        }

        return $lines;
    }
}
