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

namespace aiprovider_ragflow\local;

use core_external\external_api;

/**
 * Central authorisation for everything that takes a block instance, a placement or a document id from the
 * client. A client-supplied context never authorises another object: access is always checked on the object
 * the request actually uses.
 *
 * @package    aiprovider_ragflow
 * @copyright  2026 RAGcon GmbH <info@ragcon.ai>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /**
     * Authorise the use of a block instance on a page.
     *
     * The user needs access to the place the block lives in, the capabilities in the block's own context,
     * and the page (client-supplied, it drives the course scoping) must be one the block is shown on.
     *
     * @param int $blockinstanceid
     * @param int $pagecontextid The client-supplied context id of the page.
     * @param string[] $blocknames The block types this request may use.
     * @return \stdClass {blockname: string, context: \context_block, courseid: int}
     */
    public static function require_block(int $blockinstanceid, int $pagecontextid, array $blocknames): \stdClass {
        global $DB;
        $record = $DB->get_record(
            'block_instances',
            ['id' => $blockinstanceid],
            'id, blockname, parentcontextid, showinsubcontexts'
        );
        if (!$record || !in_array($record->blockname, $blocknames, true)) {
            throw new \invalid_parameter_exception('unknown block instance.');
        }
        $context = \context_block::instance($record->id);
        $parent = \context::instance_by_id($record->parentcontextid);
        self::require_context($parent);
        require_capability('moodle/block:view', $context);

        $page = \context::instance_by_id($pagecontextid);
        $onparent = in_array((int) $page->id, [(int) $parent->id, (int) $context->id], true);
        $below = $record->showinsubcontexts
            && in_array((int) $parent->id, array_map('intval', $page->get_parent_context_ids()), true);
        if (!$onparent && !$below) {
            throw new \invalid_parameter_exception('the block is not shown in this context.');
        }
        if (!$onparent) {
            self::require_context($page);
            require_capability('moodle/block:view', $page);
        }
        if ($record->blockname === 'ragflowtutor') {
            // Checked on the block; a block shown site- or category-wide sits above the courses, where course
            // roles do not apply, so there it is the (verified) page that counts.
            if ($onparent || $parent->get_course_context(false)) {
                require_capability('block/ragflowtutor:use', $context);
            }
            if (!$onparent) {
                require_capability('block/ragflowtutor:use', $page);
            }
        }
        $coursecontext = $page->get_course_context(false);
        return (object) [
            'blockname' => $record->blockname,
            'context' => $context,
            'courseid' => $coursecontext ? (int) $coursecontext->instanceid : 0,
        ];
    }

    /**
     * Authorise the use of a placement: its own :use capability, which is a system-level one.
     *
     * @param string $component
     * @return void
     */
    public static function require_placement(string $component): void {
        self::require_placement_component($component);
        require_capability(self::placement_capability($component), \context_system::instance());
    }

    /**
     * Require the component to be an installed placement with its own :use capability.
     *
     * @param string $component
     * @return void
     */
    public static function require_placement_component(string $component): void {
        if (strpos($component, 'aiplacement_') !== 0 || !get_capability_info(self::placement_capability($component))) {
            throw new \invalid_parameter_exception('component must be an aiplacement plugin.');
        }
    }

    /**
     * Whether a document belongs to a dataset and satisfies a metadata condition. Fails closed: a document
     * that cannot be looked up is not allowed.
     *
     * @param string $base RAGflow base URL.
     * @param string $key RAGflow API key.
     * @param string $dataset
     * @param string $document
     * @param array $conditions Metadata conditions ({name, comparison_operator: in, value: string[]}), all must match.
     * @return bool
     */
    public static function document_allowed(
        string $base,
        string $key,
        string $dataset,
        string $document,
        array $conditions = []
    ): bool {
        $doc = \aiprovider_ragflow\helper::get_document($base, $key, $dataset, $document);
        return $doc !== null && self::metadata_matches($doc->meta, $conditions);
    }

    /**
     * Authorise a durable (token-less) document link of saved AI content for the current user: access to the
     * context the content lives in, and to the course and activity the document comes from.
     *
     * @param \context $context The context of the saved content.
     * @param string $action The text action (e.g. generate_text).
     * @param string $dataset
     * @param string $document
     * @return \stdClass|null {base, key}, or null when not allowed.
     */
    public static function action_document(\context $context, string $action, string $dataset, string $document): ?\stdClass {
        if (!isloggedin() || isguestuser()) {
            return null;
        }
        self::require_context($context);
        $authz = \aiprovider_ragflow\helper::action_download_context($action);
        if ($authz === null || !in_array($dataset, $authz->datasets, true)) {
            return null;
        }
        $doc = \aiprovider_ragflow\helper::get_document($authz->base, $authz->key, $dataset, $document);
        if ($doc === null) {
            return null;
        }
        $settings = $authz->settings;
        if (($settings['datasource'] ?? '') === 'external') {
            $allowed = self::metadata_matches($doc->meta, [['name' => 'external_sharing', 'value' => ['1']]]);
        } else {
            $field = trim((string) ($settings['coursemetadatafield'] ?? '')) ?: 'course_id';
            $allowed = self::can_access_source($doc->meta, $field);
        }
        return $allowed ? (object) ['base' => $authz->base, 'key' => $authz->key] : null;
    }

    /**
     * Whether the current user may access the course (and activity) a document of this Moodle comes from.
     * A document without such metadata is not tied to a course.
     *
     * @param array $meta Document metadata.
     * @param string $field The metadata field holding the course id.
     * @return bool
     */
    private static function can_access_source(array $meta, string $field): bool {
        global $CFG, $DB;
        $urls = array_map(fn($url) => rtrim($url, '/'), self::values($meta, 'moodle_url'));
        $courseids = self::values($meta, $field);
        if (!$courseids || !in_array(rtrim($CFG->wwwroot, '/'), $urls, true)) {
            return true;
        }
        foreach ($courseids as $courseid) {
            $course = $DB->get_record('course', ['id' => (int) $courseid]);
            if (!$course || !can_access_course($course, null, '', true)) {
                return false;
            }
            foreach (self::values($meta, 'module_id') as $cmid) {
                $cms = get_fast_modinfo($course)->get_cms();
                if (!isset($cms[(int) $cmid]) || !$cms[(int) $cmid]->uservisible) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether document metadata satisfies all conditions (compared as strings, like RAGflow does).
     *
     * @param array $meta
     * @param array $conditions
     * @return bool
     */
    private static function metadata_matches(array $meta, array $conditions): bool {
        foreach ($conditions as $condition) {
            $condition = (array) $condition;
            $wanted = array_map('strval', (array) $condition['value']);
            if (!array_intersect(self::values($meta, (string) $condition['name']), $wanted)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A metadata field as a list of strings.
     *
     * @param array $meta
     * @param string $field
     * @return string[]
     */
    private static function values(array $meta, string $field): array {
        $values = array_filter((array) ($meta[$field] ?? []), 'is_scalar');
        return array_values(array_filter(array_map(fn($v) => trim((string) $v), $values), fn($v) => $v !== ''));
    }

    /**
     * Require access to a context: course enrolment/visibility and activity visibility; a personal context
     * only to its owner.
     *
     * @param \context $context
     * @return void
     */
    private static function require_context(\context $context): void {
        global $USER;
        $usercontext = ($context->contextlevel == CONTEXT_USER) ? $context : null;
        foreach ($context->get_parent_contexts() as $parent) {
            if ($parent->contextlevel == CONTEXT_USER) {
                $usercontext = $parent;
            }
        }
        if ($usercontext && (int) $usercontext->instanceid !== (int) $USER->id) {
            throw new \required_capability_exception($context, 'moodle/block:view', 'nopermissions', '');
        }
        external_api::validate_context($context);
    }

    /**
     * The :use capability of a placement.
     *
     * @param string $component
     * @return string
     */
    private static function placement_capability(string $component): string {
        return 'aiplacement/' . substr($component, strlen('aiplacement_')) . ':use';
    }
}
