<?php

declare(strict_types = 1);

namespace Register\Admin\Validator;

use Register\AdminYard\Validator\Length;
use Register\AdminYard\Validator\ValidatorInterface;
use Register\Content\TagRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TagNames implements ValidatorInterface
{
    public function __construct(private TagRepository $tags)
    {
    }

    /** @return list<string> */
    #[\Override]
    public function getValidationErrors(mixed $value, TranslatorInterface $translator): array
    {
        if (!\is_string($value)) {
            throw new \InvalidArgumentException('Tag names must be a string.');
        }

        $length = new Optional(new Length(max: TagRepository::MAX_NAME_LENGTH));
        $names = [];
        foreach (explode(',', $value) as $tag) {
            $name = trim($tag);
            if ($name === '') {
                continue;
            }

            $errors = $length->getValidationErrors($name, $translator);
            if ($errors !== []) {
                return $errors;
            }

            $names[] = $name;
        }

        return $this->tags->canAssignNames($names) ? [] : [
            $translator->trans('Tags must contain only letters, numbers and spaces.'),
        ];
    }
}
