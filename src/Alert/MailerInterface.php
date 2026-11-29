<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

interface MailerInterface
{
    public function send(EmailMessage $message): void;
}
