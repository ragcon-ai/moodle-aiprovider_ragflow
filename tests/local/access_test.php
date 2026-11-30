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

use aiprovider_ragflow\external\chat_generate;
use aiprovider_ragflow\external\chat_history;
use aiprovider_ragflow\external\download_url;
use aiprovider_ragflow\external\search;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * Authorisation tests: a client-supplied context, block or document id never opens another course's data.
 *
 * @package    aiprovider_ragflow
 * @copyright  2026 RAGcon GmbH <info@ragcon.ai>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access::class)]
#[CoversClass(chat_generate::class)]
#[CoversClass(download_url::class)]
#[CoversClass(search::class)]
final class access_test extends \advanced_testcase {
    /** @var \stdClass The course the student is enrolled in. */
    private \stdClass $own;

    /** @var \stdClass A course the student cannot access. */
    private \stdClass $foreign;

    /** @var \stdClass The student. */
    private \stdClass $student;

    /** @var array Document metadata by document id (documents of dataset ds1). */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->own = $generator->create_course();
        $this->foreign = $generator->create_course();
        $this->student = $generator->create_and_enrol($this->own, 'student');
        $this->documents = [
            'docplain' => [],
            'docown' => ['course_id' => (int) $this->own->id, 'moodle_url' => $CFG->wwwroot],
            'docforeign' => ['course_id' => (int) $this->foreign->id, 'moodle_url' => $CFG->wwwroot],
        ];
        $DB->insert_record('ai_providers', (object) [
            'name' => 'RAGflow',
            'provider' => 'aiprovider_ragflow\\provider',
            'enabled' => 1,
            'config' => json_encode(['baseurl' => 'https://ragflow.example.com', 'apikey' => 'k']),
            'actionconfig' => json_encode(['core_ai\\aiactions\\generate_text' => ['settings' => ['chatid' => 'chat1']]]),
        ]);
        ['mock' => $mock] = $this->get_mocked_http_client();
        for ($i = 0; $i < 30; $i++) {
            $mock->append(fn(RequestInterface $request) => $this->ragflow($request));
        }
        $this->setUser($this->student);
    }

    /**
     * The mocked RAGflow.
     *
     * @param RequestInterface $request
     * @return Response
     */
    private function ragflow(RequestInterface $request): Response {
        $path = $request->getUri()->getPath();
        parse_str($request->getUri()->getQuery(), $query);
        if (str_contains($path, 'chat/completions')) {
            $data = ['choices' => [['message' => ['content' => 'Answer'], 'finish_reason' => 'stop']]];
        } else if (str_contains($path, '/documents')) {
            $id = $query['id'] ?? '';
            $data = (str_contains($path, '/ds1/') && isset($this->documents[$id]))
                ? ['code' => 0, 'data' => ['docs' => [['id' => $id, 'meta_fields' => $this->documents[$id]]]]]
                : ['code' => 102, 'message' => "you don't own the document"];
        } else if (str_contains($path, '/datasets')) {
            $data = ['code' => 0, 'data' => [['id' => 'ds1', 'name' => 'KB']]];
        } else {
            $data = ['code' => 0, 'data' => ['chats' => [
                ['id' => 'chat1', 'name' => 'Assistant', 'llm_id' => 'llm', 'dataset_ids' => ['ds1']],
            ]]];
        }
        return new Response(200, [], json_encode($data));
    }

    /**
     * Create a block instance (without requiring the block plugin to be installed).
     *
     * @param string $name
     * @param \context $parent
     * @param array $config
     * @param bool $subcontexts Shown in sub-contexts too.
     * @return int
     */
    private function block(string $name, \context $parent, array $config, bool $subcontexts = false): int {
        global $DB;
        $id = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => $name,
            'parentcontextid' => $parent->id,
            'showinsubcontexts' => (int) $subcontexts,
            'requiredbytheme' => 0,
            'pagetypepattern' => '*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize((object) $config)),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        \context_block::instance($id);
        return $id;
    }

    /**
     * Create a Tutor block; the test is skipped when that plugin is not installed.
     *
     * @param \context $parent
     * @param array $config
     * @param bool $subcontexts
     * @return int
     */
    private function tutor(\context $parent, array $config = [], bool $subcontexts = false): int {
        if (!get_capability_info('block/ragflowtutor:use')) {
            $this->markTestSkipped('block_ragflowtutor is not installed.');
        }
        return $this->block('ragflowtutor', $parent, $config + ['chatid' => 'chat1', 'datasource' => 'wholekb'], $subcontexts);
    }

    /**
     * The short name of the exception a call fails with, or '' when it succeeds.
     *
     * @param callable $call
     * @return string
     */
    private function failure(callable $call): string {
        try {
            $call();
        } catch (\Throwable $e) {
            return substr(strrchr('\\' . get_class($e), '\\'), 1);
        }
        return '';
    }

    /**
     * The course context of a course.
     *
     * @param \stdClass $course
     * @return \context_course
     */
    private static function ctx(\stdClass $course): \context_course {
        return \context_course::instance($course->id);
    }

    /**
     * The document sources of a Tutor.
     *
     * @return array
     */
    public static function datasource_provider(): array {
        return [
            'wholekb' => ['wholekb'],
            'thismoodle' => ['thismoodle'],
            'thiscourse' => ['thiscourse'],
            'external' => ['external'],
        ];
    }

    /**
     * Chat: another course's Tutor cannot be used, whatever its document source and the page context supplied.
     *
     * @param string $datasource
     */
    #[DataProvider('datasource_provider')]
    public function test_chat_foreign_block_denied(string $datasource): void {
        $config = ['datasource' => $datasource, 'kbid' => 'ds1'];
        $blockid = $this->tutor(self::ctx($this->foreign), $config);
        foreach ([self::ctx($this->own)->id, self::ctx($this->foreign)->id, \context_system::instance()->id] as $contextid) {
            $this->assertNotSame('', $this->failure(fn() => chat_generate::execute($contextid, 'Hi', '', $blockid)));
        }
        // The same block in the own course answers.
        $own = $this->tutor(self::ctx($this->own), $config);
        $this->assertTrue(chat_generate::execute(self::ctx($this->own)->id, 'Hi', '', $own)['success']);
    }

    /**
     * Chat: the own course's Tutor works on its course page and, if shown there, on activity pages.
     */
    public function test_chat_own_block_allowed(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->own->id]);
        $modulecontext = \context_module::instance($page->cmid);
        $here = $this->tutor(self::ctx($this->own));
        $everywhere = $this->tutor(self::ctx($this->own), [], true);

        $this->assertTrue(chat_generate::execute(self::ctx($this->own)->id, 'Hi', '', $here)['success']);
        $this->assertTrue(chat_generate::execute($modulecontext->id, 'Hi', '', $everywhere)['success']);
        $this->assertSame(
            'invalid_parameter_exception',
            $this->failure(fn() => chat_generate::execute($modulecontext->id, 'Hi', '', $here))
        );
    }

    /**
     * Chat: a user enrolled in both courses cannot combine one course's block with the other's page.
     */
    public function test_chat_page_must_show_block(): void {
        $this->getDataGenerator()->enrol_user($this->student->id, $this->foreign->id, 'student');
        $blockid = $this->tutor(self::ctx($this->own));
        $this->assertSame(
            'invalid_parameter_exception',
            $this->failure(fn() => chat_generate::execute(self::ctx($this->foreign)->id, 'Hi', '', $blockid))
        );
    }

    /**
     * Chat: the Tutor's :use capability is checked on the block.
     */
    public function test_chat_requires_use_capability(): void {
        global $DB;
        $blockid = $this->tutor(self::ctx($this->own));
        $role = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('block/ragflowtutor:use', CAP_PROHIBIT, $role, \context_block::instance($blockid)->id, true);
        $this->assertSame(
            'required_capability_exception',
            $this->failure(fn() => chat_generate::execute(self::ctx($this->own)->id, 'Hi', '', $blockid))
        );
    }

    /**
     * Chat: a site-wide Tutor on a shared Moodle KB does not answer without a course to scope to.
     */
    public function test_chat_shared_kb_needs_course(): void {
        $blockid = $this->tutor(\context_system::instance(), ['datasource' => 'thismoodle'], true);
        $system = \context_system::instance()->id;
        $this->assertTrue(chat_generate::execute(self::ctx($this->own)->id, 'Hi', '', $blockid)['success']);
        $this->assertNotSame('', $this->failure(fn() => chat_generate::execute(self::ctx($this->foreign)->id, 'Hi', '', $blockid)));
        $this->assertNotSame('', $this->failure(fn() => chat_generate::execute($system, 'Hi', '', $blockid)));
        // Even a user allowed everywhere gets no unscoped answer or document from the shared KB.
        $this->setAdminUser();
        $this->assertFalse(chat_generate::execute($system, 'Hi', '', $blockid)['success']);
        $this->assertSame('', download_url::execute($system, '', $blockid, 'ds1', 'docforeign')['url']);
    }

    /**
     * Chat: a search block is not a chat block.
     */
    public function test_chat_rejects_other_blocks(): void {
        $blockid = $this->block('ragflowsearch', self::ctx($this->own), ['datasets' => ['ds1']]);
        $this->assertSame(
            'invalid_parameter_exception',
            $this->failure(fn() => chat_generate::execute(self::ctx($this->own)->id, 'Hi', '', $blockid))
        );
    }

    /**
     * Download: no link is signed through another course's search block, or through one hidden by capability.
     */
    public function test_download_search_block(): void {
        global $DB;
        $foreign = $this->block('ragflowsearch', self::ctx($this->foreign), ['datasets' => ['ds1']]);
        $own = $this->block('ragflowsearch', self::ctx($this->own), ['datasets' => ['ds1']]);
        $ownctx = self::ctx($this->own)->id;

        // Whatever page context is supplied; the system context does not open the own block either.
        $system = \context_system::instance()->id;
        foreach ([$ownctx, self::ctx($this->foreign)->id, $system] as $contextid) {
            $this->assertNotSame('', $this->failure(fn() => download_url::execute($contextid, '', $foreign, 'ds1', 'docplain')));
        }
        $this->assertNotSame('', $this->failure(fn() => download_url::execute($system, '', $own, 'ds1', 'docplain')));
        $this->assertNotSame('', download_url::execute($ownctx, '', $own, 'ds1', 'docplain')['url']);

        $role = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('moodle/block:view', CAP_PROHIBIT, $role, \context_block::instance($own)->id, true);
        $this->assertNotSame('', $this->failure(fn() => download_url::execute($ownctx, '', $own, 'ds1', 'docplain')));
    }

    /**
     * Download: no link is signed through another course's Tutor.
     */
    public function test_download_tutor_block(): void {
        $foreign = $this->tutor(self::ctx($this->foreign));
        $own = $this->tutor(self::ctx($this->own));
        $ownctx = self::ctx($this->own)->id;
        foreach ([$ownctx, self::ctx($this->foreign)->id, \context_system::instance()->id] as $contextid) {
            $this->assertNotSame('', $this->failure(fn() => download_url::execute($contextid, '', $foreign, 'ds1', 'docplain')));
        }
        $this->assertNotSame('', download_url::execute($ownctx, '', $own, 'ds1', 'docplain')['url']);
    }

    /**
     * Download: the document must belong to the dataset and lie within the block's course scope.
     */
    public function test_download_document_scope(): void {
        $ownctx = self::ctx($this->own)->id;
        $all = $this->block('ragflowsearch', self::ctx($this->own), ['datasets' => ['ds1', 'ds2']]);
        $this->assertSame('', download_url::execute($ownctx, '', $all, 'ds1', 'unknown')['url']);
        $this->assertSame('', download_url::execute($ownctx, '', $all, 'ds2', 'docplain')['url']);
        $this->assertSame('', download_url::execute($ownctx, '', $all, 'ds3', 'docplain')['url']);

        $scoped = $this->block('ragflowsearch', self::ctx($this->own), ['datasets' => ['ds1'], 'scope' => 'course']);
        $this->assertNotSame('', download_url::execute($ownctx, '', $scoped, 'ds1', 'docown')['url']);
        $this->assertSame('', download_url::execute($ownctx, '', $scoped, 'ds1', 'docforeign')['url']);
        $this->assertSame('', download_url::execute($ownctx, '', $scoped, 'ds1', 'docplain')['url']);

        $tutor = $this->tutor(self::ctx($this->own), ['datasource' => 'thismoodle']);
        $this->assertNotSame('', download_url::execute($ownctx, '', $tutor, 'ds1', 'docown')['url']);
        $this->assertSame('', download_url::execute($ownctx, '', $tutor, 'ds1', 'docforeign')['url']);
    }

    /**
     * Search and download: a block on another user's Dashboard is out of reach, the own one works.
     */
    public function test_dashboard_block_is_personal(): void {
        $other = \context_user::instance($this->getDataGenerator()->create_user()->id);
        $mine = \context_user::instance($this->student->id);
        $foreign = $this->block('ragflowsearch', $other, ['datasets' => ['ds1']]);
        $own = $this->block('ragflowsearch', $mine, ['datasets' => ['ds1']]);

        $this->assertNotSame('', $this->failure(fn() => download_url::execute($mine->id, '', $foreign, 'ds1', 'docplain')));
        $this->assertNotSame('', $this->failure(fn() => download_url::execute($other->id, '', $foreign, 'ds1', 'docplain')));
        $this->assertNotSame('', $this->failure(fn() => search::execute($other->id, 'q', $foreign)));
        $this->assertNotSame('', download_url::execute($mine->id, '', $own, 'ds1', 'docplain')['url']);
        $this->assertSame('', $this->failure(fn() => search::execute($mine->id, 'q', $own)));
    }

    /**
     * Search: another course's block is denied; a course-scoped site-wide block is scoped by the page.
     */
    public function test_search_scope(): void {
        $foreign = $this->block('ragflowsearch', self::ctx($this->foreign), ['datasets' => ['ds1']]);
        $this->assertNotSame('', $this->failure(fn() => search::execute(self::ctx($this->own)->id, 'q', $foreign)));

        $config = ['scope' => 'course', 'coursefield' => 'course_id'];
        $sitewide = $this->block('ragflowsearch', \context_system::instance(), $config + ['datasets' => ['ds1']], true);
        $block = access::require_block($sitewide, self::ctx($this->own)->id, ['ragflowsearch']);
        $this->assertSame((int) $this->own->id, $block->courseid);
        $condition = search::metadata_condition($config, $block->courseid);
        $this->assertSame([(string) $this->own->id], $condition['conditions'][0]['value']);
    }

    /**
     * Placement calls need an installed placement and its system-level capability.
     */
    public function test_placement(): void {
        $system = \context_system::instance()->id;
        foreach (['aiplacement_doesnotexist', 'block_ragflowtutor', ''] as $component) {
            $this->assertSame(
                'invalid_parameter_exception',
                $this->failure(fn() => chat_history::execute($system, $component))
            );
        }
        if (!get_capability_info('aiplacement/ragflowhelpdesk:use')) {
            $this->markTestSkipped('aiplacement_ragflowhelpdesk is not installed.');
        }
        access::require_placement('aiplacement_ragflowhelpdesk');
        $this->assertSame('', $this->failure(fn() => access::require_placement('aiplacement_ragflowhelpdesk')));
        // Prohibited at site level, allowed in the own course: still denied.
        global $CFG, $DB;
        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        unassign_capability('aiplacement/ragflowhelpdesk:use', $CFG->defaultuserroleid);
        assign_capability('aiplacement/ragflowhelpdesk:use', CAP_ALLOW, $student, self::ctx($this->own)->id, true);
        $this->assertNotSame('', $this->failure(
            fn() => download_url::execute(self::ctx($this->own)->id, 'aiplacement_ragflowhelpdesk', 0, 'ds1', 'docplain')
        ));
    }

    /**
     * Durable links: access to the content's context and to the course and activity the document is from.
     */
    public function test_action_document(): void {
        global $CFG;
        $own = self::ctx($this->own);
        $system = \context_system::instance();
        $this->assertNotNull(access::action_document($own, 'generate_text', 'ds1', 'docown'));
        $this->assertNotNull(access::action_document($system, 'generate_text', 'ds1', 'docplain'));
        $this->assertNull(access::action_document($own, 'generate_text', 'ds1', 'docforeign'));
        $this->assertNull(access::action_document($system, 'generate_text', 'ds1', 'docforeign'));
        $this->assertNull(access::action_document($own, 'generate_text', 'ds2', 'docplain'));
        $this->assertNull(access::action_document($own, 'generate_text', 'ds1', 'unknown'));
        $this->assertNull(access::action_document($own, 'generate_image', 'ds1', 'docown'));
        $this->assertNotSame('', $this->failure(
            fn() => access::action_document(self::ctx($this->foreign), 'generate_text', 'ds1', 'docplain')
        ));

        // A document of an activity hidden from the student.
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->own->id, 'visible' => 0]);
        $this->documents['dochidden'] = [
            'course_id' => [(string) $this->own->id],
            'moodle_url' => $CFG->wwwroot . '/',
            'module_id' => (int) $page->cmid,
        ];
        $this->assertNull(access::action_document($own, 'generate_text', 'ds1', 'dochidden'));

        $this->setGuestUser();
        $this->assertNull(access::action_document($system, 'generate_text', 'ds1', 'docplain'));
    }
}
