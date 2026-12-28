<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Node\CachedNodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Test\Factories;

/**
 * `GET /api/admin/logs` (ROLE_ACCESS_LOGS, else 403): global history, newest first, entries about
 * unreadable entities left out and not counted (chroot, deleted node of a chrooted user, raw
 * documents, custom form attachments without ROLE_ACCESS_CUSTOMFORMS); never the IP address.
 * Every entry of a test is in its own channel.
 */
final class LogsTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $channel;
    /** @var list<int> */
    private array $nodes = [];
    /** @var list<int> */
    private array $users = [];
    /** @var array<string, list<int>> ids to delete by table */
    private array $created = ['custom_forms' => [], 'documents' => [], 'tags' => []];

    #[\Override]
    protected function setUp(): void
    {
        $this->channel = 'apilogs'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ([[User::class, $this->users], [Node::class, array_reverse($this->nodes)]] as [$class, $ids]) {
            foreach ($ids as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM log WHERE channel = ?', [$this->channel]);
        foreach ($this->created as $table => $ids) {
            $connection->executeStatement(\sprintf('DELETE FROM %s WHERE id IN (:ids)', $table), ['ids' => [0, ...$ids]], ['ids' => ArrayParameterType::INTEGER]);
        }

        parent::tearDown();
    }

    public function testAccess(): void
    {
        self::createClient()->request('GET', '/api/admin/logs');
        self::assertProblemJson(401);
        foreach ([Persona::BACKEND_MINIMAL, Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            $this->request('/api/admin/logs', $persona);
            self::assertProblemJson(403);
        }
        $this->request('/api/admin/logs', Persona::ADMIN);
        self::assertResponseIsSuccessful();

        // Listed in the catalogue with ROLE_ACCESS_LOGS only.
        self::assertContains(Log::class, array_column($this->get('/api/admin/listings?itemsPerPage=100', Persona::ADMIN)['hydra:member'], 'key'));
        self::assertNotContains(Log::class, array_column($this->get('/api/admin/listings?itemsPerPage=100', Persona::EDITOR)['hydra:member'], 'key'));
    }

    public function testEntriesAreFilteredNewestFirst(): void
    {
        $tag = $this->createTag();
        $first = $this->insertLog(null, null, 'Logged in', '2001-02-03 08:00:00', level: 200, userId: '7');
        $second = $this->insertLog(Tag::class, (int) $tag->getId(), 'Tag updated', '2001-02-03 09:00:00', level: 300, userId: '8');
        // Same date: the id is the tiebreaker.
        $third = $this->insertLog(Tag::class, (int) $tag->getId(), 'Tag deleted', '2001-02-03 09:00:00', level: 400, userId: '8');
        $fourth = $this->insertLog(null, null, 'Next day', '2001-02-04 00:00:00', level: 200, userId: '7');

        $all = $this->get($this->uri(''), Persona::ADMIN);
        self::assertSame(4, $all['hydra:totalItems']);
        self::assertSame([$fourth, $third, $second, $first], array_column($all['hydra:member'], 'id'));
        $member = $all['hydra:member'][1];
        self::assertSame(['@id', '@type', 'id', 'loggedAt', 'level', 'levelName', 'message', 'channel', 'username', 'userId', 'entityClass', 'entityId', 'clientIp', 'additionalData'], array_keys($member));
        // IP never exposed, raw data as in the back-office.
        self::assertSame([Tag::class, (string) $tag->getId()], [$member['entityClass'], $member['entityId']]);
        self::assertNull($member['clientIp']);
        self::assertSame(['user_id' => 8], $member['additionalData']);

        $ids = fn (string $query) => array_column($this->get($this->uri($query), Persona::ADMIN)['hydra:member'], 'id');
        self::assertSame([$third, $second, $first], $ids('&day=2001-02-03'));
        self::assertSame([$third, $second], $ids('&loggedAt[after]=2001-02-03T08:30:00&loggedAt[before]=2001-02-03T23:00:00'));
        self::assertSame([$second], $ids('&day=2001-02-03&loggedAt[before]=2001-02-03T09:00:00&level[]=warning'));
        // Bounds with a time zone are the same instants.
        $utc = fn (string $local): string => rawurlencode((new \DateTimeImmutable($local))->setTimezone(new \DateTimeZone('+05:30'))->format(\DateTimeInterface::ATOM));
        self::assertSame([$third, $second], $ids('&loggedAt[after]='.$utc('2001-02-03T08:30:00').'&loggedAt[before]='.$utc('2001-02-03T23:00:00')));
        self::assertSame([$fourth, $first], $ids('&user[]=7'));
        self::assertSame([$third, $second], $ids('&entityClass[]='.urlencode(Tag::class)));
        self::assertSame([$fourth, $third, $first], $ids('&level[]=info&level[]=error'));
        self::assertSame([], $ids('&user=9'));

        foreach (['&day=2001-02-30', '&day=yesterday', '&loggedAt[since]=2001-01-01', '&loggedAt[after]=nope', '&level[]=loud', '&user[]=abc', '&loggedAt=2001'] as $query) {
            $this->request($this->uri($query), Persona::ADMIN);
            self::assertProblemJson(400);
        }
    }

    /**
     * A chrooted user reads the entries of the nodes and node-sources inside the chroot, not those
     * of the chroot node itself (NodeVoter::READ_LOGS), outside it, or of a deleted node.
     */
    public function testChrootedUserOnlyReadsEntriesInsideTheChroot(): void
    {
        $chrootId = (int) $this->connection()->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
        $inside = $this->createPage($chrootId);
        $outside = $this->createPage(null);

        $visible = [
            $this->insertLog(Node::class, (int) $inside->getNode()->getId(), 'Inside node', '2001-02-03 10:00:00'),
            $this->insertLog(NodesSources::class, (int) $inside->getId(), 'Inside source', '2001-02-03 10:00:01'),
            $this->insertLog(null, null, 'No entity', '2001-02-03 10:00:02'),
        ];
        $hidden = [
            $this->insertLog(Node::class, $chrootId, 'Chroot node', '2001-02-03 10:00:03'),
            $this->insertLog(Node::class, (int) $outside->getNode()->getId(), 'Outside node', '2001-02-03 10:00:04'),
            $this->insertLog(NodesSources::class, (int) $outside->getId(), 'Outside source', '2001-02-03 10:00:05'),
            // A node-source logged under its concrete class.
            $this->insertLog(NSPage::class, (int) $outside->getId(), 'Outside page', '2001-02-03 10:00:06'),
            $this->insertLog(Node::class, \PHP_INT_MAX, 'Deleted node', '2001-02-03 10:00:07'),
        ];

        $chrooted = $this->createUser(['ROLE_ACCESS_LOGS', 'ROLE_ACCESS_NODES'], $chrootId);
        $logs = self::createClient()->request('GET', $this->uri(''), ['auth_bearer' => $chrooted])->toArray();
        self::assertSame(\count($visible), $logs['hydra:totalItems']);
        self::assertEqualsCanonicalizing($visible, array_column($logs['hydra:member'], 'id'));
        // Nor do the facets.
        $facets = self::createClient()->request('GET', '/api/admin/listings/'.rawurlencode(Log::class).'/facets?facets[]=entityClass&facets[]=day&channel[]='.$this->channel, ['auth_bearer' => $chrooted])->toArray()['facets'];
        self::assertEqualsCanonicalizing([Node::class => 1, NodesSources::class => 1, '' => 1], array_column($facets['entityClass'], 'count', 'value'));
        self::assertSame([['value' => '2001-02-03', 'count' => \count($visible)]], $facets['day']);
        // Filtering on a hidden class does not reveal it either.
        $logs = self::createClient()->request('GET', $this->uri('&entityClass[]='.urlencode(NSPage::class)), ['auth_bearer' => $chrooted])->toArray();
        self::assertSame(0, $logs['hydra:totalItems']);

        $admin = $this->get($this->uri(''), Persona::ADMIN);
        self::assertEqualsCanonicalizing([...$visible, ...$hidden], array_column($admin['hydra:member'], 'id'));
    }

    /**
     * Entries of raw documents are never listed, those of custom form attachments only with
     * ROLE_ACCESS_CUSTOMFORMS, as the documents listing. Same for the entries of their translations.
     */
    public function testDocumentEntriesFollowTheDocumentsListing(): void
    {
        $public = $this->createDocument(false, false);
        $raw = $this->createDocument(false, true);
        $attachment = $this->attachToAnswer($this->createDocument(true, false));
        $publicLog = $this->insertLog(Document::class, (int) $public->getId(), 'Public', '2001-02-03 10:00:00');
        $rawLog = $this->insertLog(Document::class, (int) $raw->getId(), 'Raw', '2001-02-03 10:00:01');
        $attachmentLog = $this->insertLog(Document::class, (int) $attachment->getId(), 'Attachment', '2001-02-03 10:00:02');
        $deletedLog = $this->insertLog(Document::class, \PHP_INT_MAX, 'Deleted', '2001-02-03 10:00:03');
        $translationLogs = [];
        foreach (['public' => $public, 'raw' => $raw, 'attachment' => $attachment] as $label => $document) {
            $translationLogs[$label] = $this->insertLog(DocumentTranslation::class, $this->translateDocument($document), 'Translation', '2001-02-03 10:00:05');
        }
        $deletedTranslationLog = $this->insertLog(DocumentTranslation::class, \PHP_INT_MAX, 'Deleted translation', '2001-02-03 10:00:06');
        // Written with a proxy class by a process still running the previous code: hidden, whatever the document.
        $proxyLog = $this->insertLog('Proxies\\__CG__\\'.Document::class, (int) $attachment->getId(), 'Proxy', '2001-02-03 10:00:04');

        self::assertEqualsCanonicalizing([$publicLog, $attachmentLog, $deletedLog, $translationLogs['public'], $translationLogs['attachment'], $deletedTranslationLog], array_column($this->get($this->uri(''), Persona::ADMIN)['hydra:member'], 'id'));
        $withoutCustomForms = $this->createUser(['ROLE_ACCESS_LOGS', 'ROLE_ACCESS_DOCUMENTS'], null);
        $logs = self::createClient()->request('GET', $this->uri(''), ['auth_bearer' => $withoutCustomForms])->toArray();
        // A deleted document may have been an attachment: hidden without ROLE_ACCESS_CUSTOMFORMS.
        self::assertSame(2, $logs['hydra:totalItems']);
        self::assertEqualsCanonicalizing([$publicLog, $translationLogs['public']], array_column($logs['hydra:member'], 'id'));
        self::assertNotContains($rawLog, array_column($logs['hydra:member'], 'id'));
        self::assertNotContains($proxyLog, array_column($logs['hydra:member'], 'id'));
    }

    /**
     * The listing counts what the collection lists, for an actor evaluated without request.
     */
    public function testCollectionAndListingAgree(): void
    {
        $this->insertLog(null, null, 'One', '2001-02-03 10:00:00');
        $this->insertLog(null, null, 'Two', '2001-02-03 11:00:00');
        $registry = self::getContainer()->get(AdminListingRegistry::class);
        self::assertInstanceOf(AdminListingRegistry::class, $registry);
        $listing = $registry->get(Log::class);
        self::assertNotNull($listing);
        $user = self::persona(Persona::ADMIN);
        $actor = Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        [$items, $total] = $listing->page($actor, ['channel' => [$this->channel]], 0, 1);
        self::assertSame(2, $total);
        self::assertSame(2, $listing->count($actor, ['channel' => [$this->channel]]));
        self::assertSame([$this->get($this->uri('&itemsPerPage=1'), Persona::ADMIN)['hydra:member'][0]['id']], array_map(fn (object $log) => $log instanceof Log ? $log->getId() : null, $items));
    }

    /**
     * Entries grouped by page, author and day: the changes of a block belong to its page.
     */
    public function testActivityGroupsEntriesByPageAuthorAndDay(): void
    {
        $page = $this->createPage(null);
        $pageId = (int) $page->getNode()->getId();
        $page->setTitle('Activity page');
        $this->em()->flush();
        $block = $this->createBlock($this->createBlock($pageId));
        $tag = $this->createTag();

        $this->insertLog(Node::class, $pageId, 'Page', '2001-02-03 08:00:00', userId: '7');
        $this->insertLog(NodesSources::class, (int) $page->getId(), 'Source', '2001-02-03 09:00:00', userId: '7');
        $this->insertLog(NSPage::class, (int) $page->getId(), 'Source', '2001-02-03 09:30:00', userId: '7');
        $last = $this->insertLog(Node::class, $block, 'Block', '2001-02-03 10:00:00', userId: '7');
        $other = $this->insertLog(Node::class, $block, 'Block', '2001-02-03 11:00:00', userId: '8');
        $nextDay = $this->insertLog(Node::class, $block, 'Block', '2001-02-04 00:00:00', userId: '7');
        $tagLog = $this->insertLog(Tag::class, (int) $tag->getId(), 'Tag', '2001-02-03 07:00:00', level: 400, userId: '7');
        $deleted = $this->insertLog(NodesSources::class, \PHP_INT_MAX, 'Deleted', '2001-02-03 06:00:00', userId: '7');
        $this->insertLog(null, null, 'Logged in', '2001-02-03 05:00:00');
        $login = $this->insertLog(null, null, 'Logged in', '2001-02-03 05:00:01');

        $activity = $this->get($this->activityUri('&loggedAt[after]=2001-01-10&loggedAt[before]=2001-02-05'), Persona::ADMIN);
        self::assertSame(6, $activity['hydra:totalItems']);
        self::assertSame([$nextDay, $other, $last, $tagLog, $deleted, $login], array_column($activity['hydra:member'], 'id'));
        $group = $activity['hydra:member'][2];
        self::assertSame(['@id', '@type', 'id', 'day', 'userId', 'username', 'entityClass', 'entityId', 'label', 'labelLocale', 'entries', 'blocks', 'firstAt', 'lastAt', 'lastMessage'], array_keys($group));
        self::assertSame(
            ['2001-02-03', 7, 'logs_user_7', Node::class, (string) $pageId, 'Activity page', $page->getTranslation()->getLocale(), 4, 1, 'Block'],
            array_map(fn (string $key) => $group[$key], ['day', 'userId', 'username', 'entityClass', 'entityId', 'label', 'labelLocale', 'entries', 'blocks', 'lastMessage']),
        );
        self::assertStringStartsWith('2001-02-03T08:00:00', $group['firstAt']);
        self::assertStringStartsWith('2001-02-03T10:00:00', $group['lastAt']);
        self::assertSame([NodesSources::class, (string) \PHP_INT_MAX, null, 0], [$activity['hydra:member'][4]['entityClass'], $activity['hydra:member'][4]['entityId'], $activity['hydra:member'][4]['label'], $activity['hydra:member'][4]['blocks']]);
        self::assertSame([null, null, null, 2], [$activity['hydra:member'][5]['entityClass'], $activity['hydra:member'][5]['userId'], $activity['hydra:member'][5]['label'], $activity['hydra:member'][5]['entries']]);

        // Paginated on the groups; same filters as the entries, by default without the old ones.
        $second = $this->get($this->activityUri('&itemsPerPage=2&page=2&loggedAt[after]=2001-01-10&loggedAt[before]=2001-02-05'), Persona::ADMIN);
        self::assertSame([6, [$last, $tagLog]], [$second['hydra:totalItems'], array_column($second['hydra:member'], 'id')]);
        self::assertSame([$other], array_column($this->get($this->activityUri('&day=2001-02-03&user[]=8'), Persona::ADMIN)['hydra:member'], 'id'));
        self::assertSame([$tagLog], array_column($this->get($this->activityUri('&day=2001-02-03&level[]=error'), Persona::ADMIN)['hydra:member'], 'id'));
        self::assertSame(0, $this->get($this->activityUri(''), Persona::ADMIN)['hydra:totalItems']);
        self::assertSame(6, $this->get($this->activityUri('&loggedAt[before]=2001-02-05'), Persona::ADMIN)['hydra:totalItems']);

        // Counts by day and author, equal to the filtered totals.
        $facets = $this->get('/api/admin/listings/'.rawurlencode(Log::class.'::activity').'/facets?facets[]=day&facets[]=user&loggedAt[before]=2001-02-05&channel[]='.$this->channel, Persona::ADMIN)['facets'];
        self::assertSame([['value' => '2001-02-03', 'count' => 5], ['value' => '2001-02-04', 'count' => 1]], $facets['day']);
        self::assertSame([['value' => 7, 'count' => 4], ['value' => null, 'count' => 1], ['value' => 8, 'count' => 1]], $facets['user']);
        self::assertSame(4, $this->get($this->activityUri('&loggedAt[before]=2001-02-05&user[]=7'), Persona::ADMIN)['hydra:totalItems']);

        // The period is bounded, whole days included.
        self::assertSame(6, $this->get($this->activityUri('&loggedAt[after]=2000-02-05&loggedAt[before]=2001-02-05'), Persona::ADMIN)['hydra:totalItems']);
        foreach (['&loggedAt[after]=2001-01-01', '&loggedAt[after]=1999-01-01&loggedAt[before]=2001-02-05', '&day=yesterday', '&level[]=loud'] as $query) {
            $this->request($this->activityUri($query), Persona::ADMIN);
            self::assertProblemJson(400);
        }
        foreach ([Persona::BACKEND_MINIMAL, Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            $this->request($this->activityUri(''), $persona);
            self::assertProblemJson(403);
        }
    }

    /**
     * Same entries as the global history; a page the user may not read is never given for its blocks.
     */
    public function testActivityFollowsTheRightsOfTheHistory(): void
    {
        $outside = $this->createPage(null);
        $outsideId = (int) $outside->getNode()->getId();
        $chrootId = $this->createBlock($outsideId);
        $inside = $this->createBlock($chrootId);
        $this->insertLog(Node::class, $outsideId, 'Page', '2001-02-03 08:00:00');
        $this->insertLog(Node::class, $chrootId, 'Chroot', '2001-02-03 08:00:00');
        $this->insertLog(Node::class, $inside, 'Inside', '2001-02-03 08:00:00');
        $this->insertLog(Node::class, \PHP_INT_MAX, 'Deleted', '2001-02-03 08:00:00');

        $labels = [];
        $records = function (string $secret) use (&$labels): array {
            $activity = self::createClient()->request('GET', $this->activityUri('&day=2001-02-03'), ['auth_bearer' => $secret])->toArray();
            self::assertSame(\count($activity['hydra:member']), $activity['hydra:totalItems']);

            $labels = array_column($activity['hydra:member'], 'label', 'entityId');

            return array_column($activity['hydra:member'], 'entries', 'entityId');
        };
        self::assertEquals([$inside => 1], $records($this->createUser(['ROLE_ACCESS_LOGS', 'ROLE_ACCESS_NODES'], $chrootId)));
        self::assertEquals([$outsideId => 3, \PHP_INT_MAX => 1], $records($this->createUser(['ROLE_ACCESS_LOGS', 'ROLE_ACCESS_NODES'], null)));
        self::assertSame($outside->getTitle(), $labels[$outsideId]);
        // The nodes are not readable without ROLE_ACCESS_NODES: the history as logged, no page.
        self::assertEquals([$outsideId => 1, $chrootId => 1, $inside => 1, \PHP_INT_MAX => 1], $records($this->createUser(['ROLE_ACCESS_LOGS'], null)));
        self::assertNotSame($outside->getTitle(), $labels[$outsideId]);
    }

    private function activityUri(string $query): string
    {
        return '/api/admin/activity?itemsPerPage=50&channel[]='.$this->channel.$query;
    }

    /**
     * @return int id of a node of an unreachable type
     */
    private function createBlock(int $parentId): int
    {
        $source = $this->createPage($parentId);
        $source->getNode()->setShadow(true);
        $this->em()->flush();

        return (int) $source->getNode()->getId();
    }

    private function uri(string $query): string
    {
        return '/api/admin/logs?itemsPerPage=50&channel[]='.$this->channel.$query;
    }

    private function insertLog(?string $entityClass, ?int $entityId, string $message, string $datetime, int $level = 200, ?string $userId = null): int
    {
        $this->connection()->insert('log', [
            'user_id' => $userId,
            'username' => null !== $userId ? 'logs_user_'.$userId : null,
            'datetime' => $datetime,
            'client_ip' => '10.0.0.1',
            'channel' => $this->channel,
            'entity_class' => $entityClass,
            'entity_id' => null !== $entityId ? (string) $entityId : null,
            'additional_data' => null !== $userId ? json_encode(['user_id' => (int) $userId], \JSON_THROW_ON_ERROR) : null,
            'level' => $level,
            'message' => $message,
        ]);

        return (int) $this->connection()->lastInsertId();
    }

    private function createPage(?int $parentId): NSPage
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);
        $parent = null !== $parentId ? $this->em()->find(Node::class, $parentId) : null;

        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation, parent: $parent, flush: true);
        self::assertInstanceOf(NSPage::class, $source);
        if (null !== $parent) {
            // The back-office purges it on node creation events, not dispatched here.
            $container->get(CachedNodeOffspringResolverInterface::class)->purgeOffspringCache($parent);
        }
        $this->nodes[] = (int) $source->getNode()->getId();

        return $source;
    }

    private function createTag(): Tag
    {
        $tag = (new Tag())->setTagName($this->channel);
        $this->em()->persist($tag);
        $this->em()->flush();
        $this->created['tags'][] = (int) $tag->getId();

        return $tag;
    }

    private function createDocument(bool $private, bool $raw): Document
    {
        $document = (new Document())
            ->setFilename($this->channel.'_'.uniqid().'.pdf')
            ->setMimeType('application/pdf')
            ->setFolder('apitest')
            ->setPrivate($private)
            ->setRaw($raw);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created['documents'][] = (int) $document->getId();

        return $document;
    }

    private function translateDocument(Document $document): int
    {
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $documentTranslation = (new DocumentTranslation())->setTranslation($translation);
        $documentTranslation->setDocument($document);
        $this->em()->persist($documentTranslation);
        $this->em()->flush();

        return (int) $documentTranslation->getId();
    }

    private function attachToAnswer(Document $document): Document
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName('Attachment '.$this->channel);
        $em->persist($customForm);
        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(FieldType::DOCUMENTS_T);
        $customForm->addField($field);
        $em->persist($field);
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $em->persist($answer);
        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($em->getReference(Document::class, $document->getId()));
        $em->persist($attribute);
        $em->flush();
        // Custom form removal cascades to its answers and their attributes.
        array_unshift($this->created['custom_forms'], (int) $customForm->getId());

        return $document;
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?int $chrootId): string
    {
        $user = new User();
        $user->setUsername('logs-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chrootId ? $this->em()->find(Node::class, $chrootId) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'logs test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function request(string $uri, Persona $persona): void
    {
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken($persona)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }
}
