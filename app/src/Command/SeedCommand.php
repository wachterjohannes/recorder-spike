<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Article;
use App\Entity\Comment;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:seed', description: 'Create the schema and 200 articles with 3 comments each')]
final class SeedCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tool = new SchemaTool($this->em);
        $meta = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);
        for ($i = 1; $i <= 200; ++$i) {
            $article = new Article('Article '.$i);
            $this->em->persist($article);
            for ($c = 1; $c <= 3; ++$c) {
                $this->em->persist(new Comment($article, 'Comment '.$c));
            }
        }
        $this->em->flush();
        $output->writeln('seeded');

        return Command::SUCCESS;
    }
}
