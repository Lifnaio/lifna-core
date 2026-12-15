<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

/**
 * Renders the first-boot script that installs the Pod agent and enrols it. The enrolment token is
 * single-use and short-lived, which matters because user data stays readable from the metadata service.
 */
class PodCloudInit
{
    public function render(string $coreUrl, string $enrolmentToken, string $agentVersion): string
    {
        $args = $this->installerArgs($coreUrl, $enrolmentToken, $agentVersion);
        $fetch = 'curl -fsSL -o /root/lifna-pod-install.sh ' . escapeshellarg($this->installerUrl($agentVersion));

        return <<<YAML
#cloud-config
package_update: true
package_upgrade: true
packages:
  - unattended-upgrades
  - fail2ban
runcmd:
  - [ sh, -c, {$this->quote($fetch)} ]
  - [ sh, -c, {$this->quote('bash /root/lifna-pod-install.sh ' . $args . ' > /var/log/lifna-pod-install.log 2>&1')} ]
  - [ sh, -c, 'rm -f /root/lifna-pod-install.sh' ]

YAML;
    }

    /** The command an operator runs as root on their own Ubuntu server to join it to Core. */
    public function installCommand(string $coreUrl, string $enrolmentToken, string $agentVersion): string
    {
        return 'curl -fsSL ' . escapeshellarg($this->installerUrl($agentVersion))
            . ' | sudo bash -s -- ' . $this->installerArgs($coreUrl, $enrolmentToken, $agentVersion);
    }

    private function installerUrl(string $agentVersion): string
    {
        $ref = $agentVersion === 'latest' ? 'main' : $agentVersion;

        return 'https://raw.githubusercontent.com/lifnaio/lifna-pod/' . rawurlencode($ref) . '/deploy/install.sh';
    }

    private function installerArgs(string $coreUrl, string $enrolmentToken, string $agentVersion): string
    {
        return implode(' ', array_map(escapeshellarg(...), [
            '--core-url', $coreUrl,
            '--token', $enrolmentToken,
            '--version', $agentVersion,
            '--configure-firewall',
        ]));
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
