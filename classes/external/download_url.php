<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_ragflow\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * AJAX: mint a short-lived signed download URL for a source document, at click time. Authorises live by the
 * caller's :use capability on the placement/block and by the document's dataset being one the component's
 * assistant can access – so the signed token only needs a very short lifetime.
 *
 * @package    aiprovider_ragflow
 * @copyright  2026 RAGcon GmbH <info@ragcon.ai>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class download_url extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'The context id of the page.'),
            'component' => new external_value(PARAM_COMPONENT, 'Calling placement component (placement path).', VALUE_DEFAULT, ''),
            'blockinstanceid' => new external_value(PARAM_INT, 'The block instance id (block path).', VALUE_DEFAULT, 0),
            'dataset' => new external_value(PARAM_ALPHANUMEXT, 'RAGflow dataset id.'),
            'document' => new external_value(PARAM_ALPHANUMEXT, 'RAGflow document id.'),
        ]);
    }

    /**
     * Return a freshly signed proxy download URL, or '' if not authorised.
     *
     * @param int $contextid
     * @param string $component
     * @param int $blockinstanceid
     * @param string $dataset
     * @param string $document
     * @return array
     */
    public static function execute(
        int $contextid,
        string $component,
        int $blockinstanceid,
        string $dataset,
        string $document
    ): array {
        global $USER;
        [
            'contextid' => $contextid,
            'component' => $component,
            'blockinstanceid' => $blockinstanceid,
            'dataset' => $dataset,
            'document' => $document,
        ] = self::validate_parameters(self::execute_parameters(), [
            'contextid' => $contextid,
            'component' => $component,
            'blockinstanceid' => $blockinstanceid,
            'dataset' => $dataset,
            'document' => $document,
        ]);

        require_login(null, false);

        if ($dataset === '' || $document === '') {
            return ['url' => ''];
        }

        // Resolve provider credentials + the datasets and document metadata the caller may download from,
        // authorised on the block / placement actually used. The token is minted only for a document that
        // belongs to one of these datasets and lies within the feature's own course scope.
        $providerid = 0;
        $base = '';
        $key = '';
        $alloweddatasets = [];
        $conditions = [];

        if ($blockinstanceid > 0) {
            $block = \aiprovider_ragflow\local\access::require_block(
                $blockinstanceid,
                $contextid,
                ['ragflowtutor', 'ragflowsearch']
            );
            if ($block->blockname === 'ragflowsearch') {
                [$providerid, $base, $key] = self::provider_credentials();
                $bconf = search::block_config($blockinstanceid);
                $alloweddatasets = $bconf['datasets'];
                $conditions = search::metadata_condition($bconf, $block->courseid)['conditions'] ?? [];
            } else {
                $cfg = \aiprovider_ragflow\chat_engine::config_from_block($blockinstanceid);
                if ($cfg !== null && !($cfg->datasource === 'thismoodle' && $block->courseid <= SITEID)) {
                    $providerid = (int) $cfg->providerid;
                    $base = $cfg->base;
                    $key = $cfg->key;
                    $alloweddatasets = \aiprovider_ragflow\helper::get_chat_datasets($base, $key, $cfg->chatid);
                    $extra = \aiprovider_ragflow\chat_engine::block_metadata_extrabody($cfg, $block->courseid);
                    $conditions = $extra['metadata_condition']['conditions'] ?? [];
                }
            }
        } else {
            $context = \context::instance_by_id($contextid);
            self::validate_context($context);
            \aiprovider_ragflow\local\access::require_placement($component);
            $cfg = \aiprovider_ragflow\chat_engine::config($component);
            if ($cfg !== null) {
                $providerid = (int) $cfg->providerid;
                $base = $cfg->base;
                $key = $cfg->key;
                $alloweddatasets = \aiprovider_ragflow\helper::get_chat_datasets($base, $key, $cfg->chatid);
            }
        }

        $url = '';
        if (
            $providerid > 0 && in_array($dataset, $alloweddatasets, true)
            && \aiprovider_ragflow\local\access::document_allowed($base, $key, $dataset, $document, $conditions)
        ) {
            $url = \aiprovider_ragflow\helper::proxy_url($providerid, $dataset, $document, (int) $USER->id);
        }
        return ['url' => $url];
    }

    /**
     * Credentials of the enabled RAGflow provider instance.
     *
     * @return array [providerid, baseurl, apikey]
     */
    private static function provider_credentials(): array {
        global $DB;
        $record = $DB->get_record_select(
            'ai_providers',
            'provider = :p AND enabled = 1',
            ['p' => \aiprovider_ragflow\provider::class],
            '*',
            IGNORE_MULTIPLE
        );
        if (!$record) {
            return [0, '', ''];
        }
        $conf = json_decode($record->config, true) ?: [];
        return [(int) $record->id, rtrim((string) ($conf['baseurl'] ?? ''), '/'), (string) ($conf['apikey'] ?? '')];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'url' => new external_value(PARAM_RAW, 'Signed download URL, or empty if not authorised.'),
        ]);
    }
}
