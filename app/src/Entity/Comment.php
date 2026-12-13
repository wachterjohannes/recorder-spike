<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Comment
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'comments')]
        #[ORM\JoinColumn(nullable: false)]
        private Article $article,
        #[ORM\Column]
        private string $body,
    ) {
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getArticle(): Article
    {
        return $this->article;
    }
}
