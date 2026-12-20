<?php
declare(strict_types=1);

namespace OCA\SignMe\Search;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\AccessService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/** Finds envelopes by title in the unified search. */
class EnvelopeSearch implements IProvider
{
    private const STATUS = ['draft' => 'Draft', 'sent' => 'Waiting for signatures', 'completed' => 'Completed', 'declined' => 'Declined', 'voided' => 'Voided', 'expired' => 'Expired'];

    public function __construct(private IL10N $l, private IURLGenerator $urls, private Store $store, private AccessService $access)
    {
    }

    public function getId(): string
    {
        return 'signme';
    }

    public function getName(): string
    {
        return $this->l->t('Signatures');
    }

    public function getOrder(string $route, array $routeParameters): ?int
    {
        return str_starts_with($route, 'signme.') ? -1 : 40;
    }

    public function search(IUser $user, ISearchQuery $query): SearchResult
    {
        $term = trim($query->getTerm());
        $uid = $user->getUID();
        $owners = $this->access->canOversee($user) ? null : [$uid];
        $found = [];
        foreach ($this->store->listEnvelopes($owners, $uid, null, 20, $term) as $e) {
            $found[$e['id']] = $e;
        }
        foreach ($this->store->receivedBy($uid) as $e) {
            if (stripos((string) $e['title'], $term) !== false) {
                $found[$e['id']] = $e;
            }
        }
        $icon = $this->urls->getAbsoluteURL($this->urls->imagePath('signme', 'app-dark.svg'));
        $entries = [];
        foreach (array_slice(array_values($found), 0, $query->getLimit()) as $e) {
            $route = $e['status'] === 'draft' ? 'signme.page.prepare' : 'signme.page.show';
            $entries[] = new SearchResultEntry('', (string) $e['title'], $this->l->t(self::STATUS[$e['status']] ?? $e['status']),
                $this->urls->linkToRouteAbsolute($route, ['uid' => $e['uid']]), $icon);
        }
        return SearchResult::complete($this->getName(), $entries);
    }
}
