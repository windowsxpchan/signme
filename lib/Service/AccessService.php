<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;

/** Who may send, and who may oversee envelopes sent by others. */
class AccessService
{
    public function __construct(private IAppConfig $config, private IGroupManager $groups)
    {
    }

    /** @return string[] */
    public function senderGroups(): array
    {
        return $this->list('sender_groups');
    }

    /** @return string[] */
    public function oversightGroups(): array
    {
        return $this->list('oversight_groups');
    }

    public function allowExternal(): bool
    {
        return $this->config->getValueString('signme', 'allow_external', 'yes') === 'yes';
    }

    public function defaultRemindDays(): int
    {
        $v = $this->config->getValueInt('signme', 'default_remind_days', 3);
        return in_array($v, ReminderService::REMIND_CHOICES, true) ? $v : 3;
    }

    public function defaultExpireDays(): int
    {
        $v = $this->config->getValueInt('signme', 'default_expire_days', 0);
        return in_array($v, ReminderService::EXPIRE_CHOICES, true) ? $v : 0;
    }

    public function saveDefaults(int $remindDays, int $expireDays): void
    {
        if (!in_array($remindDays, ReminderService::REMIND_CHOICES, true) || !in_array($expireDays, ReminderService::EXPIRE_CHOICES, true)) {
            throw new \InvalidArgumentException('Invalid reminder or expiry setting');
        }
        $this->config->setValueInt('signme', 'default_remind_days', $remindDays);
        $this->config->setValueInt('signme', 'default_expire_days', $expireDays);
    }

    public function save(array $senderGroups, array $oversightGroups, bool $allowExternal): void
    {
        $clean = fn(array $g) => json_encode(array_values(array_filter(array_unique(array_map('strval', $g)), fn($x) => $x !== '' && $this->groups->groupExists($x))));
        $this->config->setValueString('signme', 'sender_groups', $clean($senderGroups));
        $this->config->setValueString('signme', 'oversight_groups', $clean($oversightGroups));
        $this->config->setValueString('signme', 'allow_external', $allowExternal ? 'yes' : 'no');
    }

    private function list(string $key): array
    {
        $v = json_decode($this->config->getValueString('signme', $key, '[]'), true);
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    private function inAny(IUser $user, array $groups): bool
    {
        foreach ($groups as $g) {
            if ($this->groups->isInGroup($user->getUID(), $g)) {
                return true;
            }
        }
        return false;
    }

    public function canSend(IUser $user): bool
    {
        $g = $this->senderGroups();
        return !$g || $this->groups->isAdmin($user->getUID()) || $this->inAny($user, $g);
    }

    /** Admins and members of an oversight group see every envelope that has been sent. */
    public function canOversee(IUser $user): bool
    {
        return $this->groups->isAdmin($user->getUID()) || $this->inAny($user, $this->oversightGroups());
    }

    /** Full access to an envelope: its owner, or an overseer once it is no longer a draft. */
    public function canManage(IUser $user, array $env): bool
    {
        if ($env['owner_uid'] === $user->getUID()) {
            return true;
        }
        return $env['status'] !== 'draft' && $this->canOversee($user);
    }
}
