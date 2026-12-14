<?php

declare(strict_types=1);

/** Read one allowlisted vehicle document reference by its owning vehicle ID. */
final class VehicleFileRepository
{
    private const COLUMNS = [
        'registration' => 'VH_REGIS_FILENAME',
        'insurance' => 'INRC_FILENAME',
        'act' => 'ACT_FILENAME',
        'tax' => 'TAX_FILENAME',
    ];

    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function reference(int $vehicleId, string $type): ?string
    {
        if ($vehicleId < 1 || !isset(self::COLUMNS[$type])) {
            throw new InvalidArgumentException('Invalid vehicle document lookup.');
        }
        $column = self::COLUMNS[$type];
        $statement = $this->connection->prepare(
            "SELECT {$column} FROM kpattgroup_admin.vehicles_data WHERE ID = :vehicle_id LIMIT 1"
        );
        $statement->bindValue(':vehicle_id', $vehicleId, PDO::PARAM_INT);
        $statement->execute();
        $reference = $statement->fetchColumn();
        if (!is_string($reference) || trim($reference) === '') {
            return null;
        }
        return $reference;
    }
}
