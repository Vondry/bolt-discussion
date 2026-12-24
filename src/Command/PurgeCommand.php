<?php

declare(strict_types=1);

namespace Bolt\Discussion\Command;

use Bolt\Discussion\Repository\DiscussionCommentRepository;
use Bolt\Discussion\Repository\DiscussionReactionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Since 2.2, deleting a comment removes its row and IP hashes are not stored. This clears what
 * older versions left in the database.
 */
#[AsCommand(
    name: 'bolt-discussion:purge',
    description: 'Remove deleted comments and stored IP hashes that versions before 2.2 kept in the database',
)]
class PurgeCommand extends Command
{
    public function __construct(
        private readonly DiscussionCommentRepository $comments,
        private readonly DiscussionReactionRepository $reactions,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Not left to the foreign keys: SQLite only cascades when they are switched on.
        $this->reactions->purgeDeleted();
        $comments = $this->comments->purgeDeleted();
        $hashes = $this->comments->clearIpHashes() + $this->reactions->clearIpHashes();

        (new SymfonyStyle($input, $output))->success(sprintf(
            'Deleted comments removed: %d. IP hashes removed: %d.',
            $comments,
            $hashes
        ));

        return Command::SUCCESS;
    }
}
