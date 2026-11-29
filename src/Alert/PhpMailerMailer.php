<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;

final class PhpMailerMailer implements MailerInterface
{
    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,
        private string $username,
        private string $password,
        private string $fromEmail,
        private string $fromName
    ) {
    }

    public function send(EmailMessage $message): void
    {
        if ($this->host === '' || $this->fromEmail === '') {
            throw new RuntimeException('SMTP host and sender address are required.');
        }

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = $this->host;
            $mail->Port = $this->port;
            $mail->SMTPAuth = $this->username !== '';
            $mail->Username = $this->username;
            $mail->Password = $this->password;
            $mail->SMTPSecure = match (strtolower($this->encryption)) {
                'ssl', 'smtps' => PHPMailer::ENCRYPTION_SMTPS,
                'tls', 'starttls' => PHPMailer::ENCRYPTION_STARTTLS,
                default => '',
            };
            $mail->SMTPAutoTLS = true;
            $mail->Timeout = 20;
            $mail->SMTPDebug = SMTP::DEBUG_OFF;
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            $mail->setFrom($this->fromEmail, $this->fromName !== '' ? $this->fromName : $this->fromEmail);
            foreach ($message->to as $recipient) {
                if (filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    $mail->addAddress($recipient);
                }
            }
            if (count($mail->getToAddresses()) === 0) {
                throw new RuntimeException('No valid alert recipients are configured.');
            }
            $mail->isHTML(true);
            $mail->Subject = $message->subject;
            $mail->Body = $message->html;
            $mail->AltBody = $message->text;
            $mail->send();
        } catch (\Throwable $e) {
            $error = preg_replace('/\s+/', ' ', $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage()) ?? 'SMTP send failed';
            throw new RuntimeException(mb_substr($error, 0, 500));
        }
    }
}
