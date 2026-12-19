<?php
declare(strict_types=1);

namespace OCA\SignMe\Dashboard;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\AccessService;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/** "Waiting for your signature", with documents you sent that are still out as a fallback. */
class PendingWidget implements IAPIWidget, IAPIWidgetV2, IIconWidget, IButtonWidget
{
    public function __construct(
        private IL10N $l,
        private IURLGenerator $urls,
        private Store $store,
        private IUserManager $users,
        private AccessService $access,
    ) {
    }

    public function getId(): string
    {
        return 'signme-pending';
    }

    public function getTitle(): string
    {
        return $this->l->t('Signatures');
    }

    public function getOrder(): int
    {
        return 30;
    }

    public function getIconClass(): string
    {
        return 'icon-signme';
    }

    public function getIconUrl(): string
    {
        return $this->urls->getAbsoluteURL($this->urls->imagePath('signme', 'app-dark.svg'));
    }

    public function getUrl(): ?string
    {
        return $this->urls->linkToRouteAbsolute('signme.page.index');
    }

    public function load(): void
    {
    }

    /** @return WidgetItem[] */
    public function getItems(string $userId, ?string $since = null, int $limit = 7): array
    {
        $icon = $this->getIconUrl();
        $items = [];
        foreach (array_slice($this->store->waitingFor($userId), 0, $limit) as $e) {
            $items[] = new WidgetItem(
                (string) $e['title'],
                $this->l->t('From %s · waiting for your signature', [$this->users->getDisplayName($e['owner_uid']) ?? $e['owner_uid']]),
                $this->urls->linkToRouteAbsolute('signme.sign.userPage', ['rid' => (int) $e['rid']]),
                $icon,
                (string) $e['rid'],
            );
        }
        $left = $limit - count($items);
        if ($left > 0) {
            foreach (array_slice($this->store->listEnvelopes([$userId], $userId, 'sent', $left), 0, $left) as $e) {
                $recips = $this->store->recipients((int) $e['id']);
                $signed = count(array_filter($recips, fn($r) => $r['status'] === 'signed'));
                $items[] = new WidgetItem(
                    (string) $e['title'],
                    $this->l->t('Sent by you · %1$d of %2$d signed', [$signed, count($recips)]),
                    $this->urls->linkToRouteAbsolute('signme.page.show', ['uid' => $e['uid']]),
                    $icon,
                    'e' . $e['id'],
                );
            }
        }
        return $items;
    }

    public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems
    {
        return new WidgetItems(
            $this->getItems($userId, $since, $limit),
            $this->l->t('Nothing waiting for your signature'),
        );
    }

    public function getWidgetButtons(string $userId): array
    {
        $buttons = [new WidgetButton(WidgetButton::TYPE_MORE, $this->urls->linkToRouteAbsolute('signme.page.index'), $this->l->t('All envelopes'))];
        $user = $this->users->get($userId);
        if ($user && $this->access->canSend($user)) {
            $buttons[] = new WidgetButton(WidgetButton::TYPE_NEW, $this->urls->linkToRouteAbsolute('signme.page.newForm'), $this->l->t('Request signatures'));
        }
        return $buttons;
    }
}
