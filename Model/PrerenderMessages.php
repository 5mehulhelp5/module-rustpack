<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model;

use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Switch rustpack/admin/prerender. The session's messages during one request the browser marks as
 * a prerender: what waited before the request did anything, how many one-time messages wait now,
 * and, when the guard refused, the way back to what waited before.
 *
 * A sticky message (MessageInterface::getIsSticky) is not a one-time message: a page render reads
 * the messages through Collection::clear(), which leaves sticky ones in the session, so a prepared
 * page cannot use one up. It does not count and is never removed here.
 *
 * Core's collection cannot remove one message (only by identifier, which plain messages share), so
 * the way back is its own clear() and then the earlier one-time messages again, the same objects
 * in their order. A sticky message added during a refused request stays; it blocks nothing.
 */
class PrerenderMessages implements ResetAfterRequestInterface
{
    /**
     * @var MessageInterface[]|false|null what waited at the first look; false: not readable; null: not looked yet
     */
    private array|false|null $before = null;

    /** @var bool */
    private bool $refused = false;

    /**
     * @param ManagerInterface $messageManager
     */
    public function __construct(private readonly ManagerInterface $messageManager)
    {
    }

    /**
     * Remember what waits now. Only the first call of a request looks. Never throws.
     *
     * @return void
     */
    public function snapshot(): void
    {
        if ($this->before !== null) {
            return;
        }
        try {
            $this->before = array_values($this->messageManager->getMessages(false)->getItems());
        } catch (\Throwable $e) {
            $this->before = false;
        }
    }

    /**
     * The one-time messages that wait now, whoever added them.
     *
     * @return int
     * @throws \RuntimeException when what waited before is not known: the caller refuses
     */
    public function pending(): int
    {
        $this->snapshot();
        if ($this->before === false) {
            throw new \RuntimeException('The messages of this session could not be read.');
        }
        return count(array_filter($this->messageManager->getMessages(false)->getItems(), [$this, 'oneTime']));
    }

    /**
     * The guard refused: take back now what this request added, and again when the request ends. Never throws.
     *
     * @return void
     */
    public function refuse(): void
    {
        $this->refused = true;
        $this->restore();
    }

    /**
     * The end of the request: after a refusal, take back what was added after the guard.
     *
     * Nothing otherwise. Never throws.
     *
     * @return void
     */
    public function settle(): void
    {
        if ($this->refused) {
            $this->restore();
        }
    }

    /**
     * @inheritdoc
     */
    public function _resetState(): void
    {
        $this->before = null;
        $this->refused = false;
    }

    /**
     * Clears the session's messages and adds back the earlier one-time ones, when this request added one.
     *
     * @return void
     */
    private function restore(): void
    {
        if (!is_array($this->before)) {
            return;
        }
        try {
            $collection = $this->messageManager->getMessages(false);
            $added = false;
            foreach ($collection->getItems() as $message) {
                if ($this->oneTime($message) && !in_array($message, $this->before, true)) {
                    $added = true;
                    break;
                }
            }
            if (!$added) {
                return;
            }
            $collection->clear();
            foreach ($this->before as $message) {
                if ($this->oneTime($message)) {
                    $collection->addMessage($message);
                }
            }
        } catch (\Throwable $e) {
            return; // the request is refused either way; what could not be taken back waits for the next real page
        }
    }

    /**
     * Whether $message is a one-time message (not sticky).
     *
     * @param mixed $message
     * @return bool
     */
    private function oneTime(mixed $message): bool
    {
        return !(is_object($message) && method_exists($message, 'getIsSticky') && $message->getIsSticky());
    }
}
