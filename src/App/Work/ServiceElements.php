<?php

declare(strict_types=1);

namespace App\Work;

use App\Core\Container;
use App\Model\CustomerService;
use App\Model\Service;
use App\Model\WorkOrder;
use App\Model\WorkOrderType;
use App\Model\WorkOrderTypeDeliverable;
use App\Model\WorkOrderTypeStep;
use App\Package\PackageCatalogService;
use App\Repository\CustomerServiceRepository;
use App\Repository\ServiceRepository;
use App\Repository\WorkOrderTypeDeliverableRepository;
use App\Repository\WorkOrderTypeRepository;

/**
 * Gli elementi di un servizio (la Brand Identity: logo, palette, social...):
 * alcuni obbligatori, altri scelti cliente per cliente, ognuno con il suo
 * prezzo. Sono le "cose da consegnare" del processo del servizio.
 *
 * La scelta si salva come elenco di id ("10,13") sul servizio del cliente e
 * sulla riga del preventivo: ne dipendono l'importo, cosa si consegna e le
 * fasi del progetto (una fase puo' valere solo per certi elementi).
 */
final class ServiceElements
{
    public function __construct(private readonly Container $container)
    {
    }

    /** @return int[] */
    public static function parse(?string $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $ids)))));
    }

    /** @return array<int, WorkOrderTypeDeliverable> id => elemento, in ordine */
    public function forService(?int $serviceId): array
    {
        if ($serviceId === null || !in_array('work_orders', PackageCatalogService::installedNames(), true)) {
            return [];
        }
        $type = $this->container->get(WorkOrderTypeRepository::class)->findByService($serviceId);
        if (!$type instanceof WorkOrderType) {
            return [];
        }
        $result = [];
        foreach ($this->container->get(WorkOrderTypeDeliverableRepository::class)->findByWorkOrderType((int) $type->id) as $element) {
            $result[(int) $element->id] = $element;
        }

        return $result;
    }

    /**
     * La scelta com'e' da salvare: solo elementi di questo servizio, con gli
     * obbligatori sempre dentro. null se il servizio non ha elementi o se non
     * e' stato scelto niente (es. un servizio venduto prima degli elementi).
     */
    public function normalize(?int $serviceId, ?string $ids): ?string
    {
        $chosen = self::parse($ids);
        $elements = $this->forService($serviceId);
        if ($elements === [] || $chosen === []) {
            return null;
        }
        $valid = array_filter($elements, static fn (WorkOrderTypeDeliverable $e) => (int) $e->alwaysIncluded === 1 || in_array((int) $e->id, $chosen, true));

        return implode(',', array_keys($valid));
    }

    /** La scelta di partenza: gli obbligatori e quelli "gia' scelti". */
    public function defaults(?int $serviceId): ?string
    {
        $ids = array_keys(array_filter(
            $this->forService($serviceId),
            static fn (WorkOrderTypeDeliverable $e) => (int) $e->alwaysIncluded === 1 || (int) $e->isDefault === 1
        ));

        return $ids !== [] ? implode(',', $ids) : null;
    }

    /** @return string[] i nomi degli elementi scelti, nell'ordine del servizio */
    public function labels(?int $serviceId, ?string $ids): array
    {
        $chosen = self::parse($ids);

        return array_values(array_map(
            static fn (WorkOrderTypeDeliverable $e) => (string) $e->label,
            array_filter($this->forService($serviceId), static fn (WorkOrderTypeDeliverable $e) => in_array((int) $e->id, $chosen, true))
        ));
    }

    /**
     * Quanto fa la scelta. null se nessuno degli elementi scelti ha un
     * prezzo: allora vale quello del servizio, o si scrive a mano.
     * Con "entrambi" price e' il canone e setup_price la parte una tantum.
     *
     * @return ?array{price:float, setup_price:?float, billing_type:string, recurrence:?string}
     */
    public function pricing(Service $service, ?string $ids): ?array
    {
        $chosen = self::parse($ids);
        $oneOff = 0.0;
        $recurring = 0.0;
        $priced = false;
        foreach ($this->forService((int) $service->id) as $element) {
            if ($element->price === null || !in_array((int) $element->id, $chosen, true)) {
                continue;
            }
            $priced = true;
            if ($this->isRecurring($element, $service)) {
                $recurring += (float) $element->price;
            } else {
                $oneOff += (float) $element->price;
            }
        }
        if (!$priced) {
            return null;
        }
        $type = $recurring > 0 ? ($oneOff > 0 ? 'entrambi' : 'ricorrente') : 'una tantum';

        return [
            'price' => round($recurring > 0 ? $recurring : $oneOff, 2),
            'setup_price' => $type === 'entrambi' ? round($oneOff, 2) : null,
            'billing_type' => $type,
            'recurrence' => $recurring > 0 ? ($service->recurrence ?: 'mensile') : null,
        ];
    }

    /** Come si paga un elemento: quello che dice lui, altrimenti come il servizio. */
    private function isRecurring(WorkOrderTypeDeliverable $element, Service $service): bool
    {
        return ($element->billingType ?: $service->billingType) === 'ricorrente';
    }

    /** Tutto quello che serve al campo "Elementi del servizio" del form. */
    public function picker(int $serviceId): array
    {
        $service = $this->container->get(ServiceRepository::class)->find($serviceId);
        if (!$service instanceof Service) {
            return ['items' => [], 'recurrence' => null];
        }

        return [
            'recurrence' => $service->recurrence ?: 'mensile',
            'href' => '/servizi/' . $serviceId,
            'items' => array_values(array_map(fn (WorkOrderTypeDeliverable $e) => [
                'id' => (int) $e->id,
                'label' => (string) $e->label,
                'description' => $e->description,
                'price' => $e->price !== null ? (float) $e->price : null,
                'recurring' => $this->isRecurring($e, $service),
                'required' => (int) $e->alwaysIncluded === 1,
                'selected' => (int) $e->alwaysIncluded === 1 || (int) $e->isDefault === 1,
            ], $this->forService($serviceId))),
        ];
    }

    /**
     * Gli elementi scelti per un progetto, dal servizio del cliente a cui e'
     * collegato. null: nessuna scelta (progetto senza servizio, o venduto
     * prima degli elementi): valgono tutte le fasi e gli obbligatori.
     *
     * @return ?int[]
     */
    public function forOrder(WorkOrder $order): ?array
    {
        if ($order->customerServiceId === null || $order->workOrderTypeId === null || !in_array('customer_services', PackageCatalogService::installedNames(), true)) {
            return null;
        }
        $sold = $this->container->get(CustomerServiceRepository::class)->find((int) $order->customerServiceId);
        if (!$sold instanceof CustomerService || $sold->serviceId === null) {
            return null;
        }
        $type = $this->container->get(WorkOrderTypeRepository::class)->findByService((int) $sold->serviceId);
        $chosen = self::parse($this->normalize((int) $sold->serviceId, $sold->elementIds));

        return $type !== null && (int) $type->id === (int) $order->workOrderTypeId && $chosen !== [] ? $chosen : null;
    }

    /** Una fase vale per questa scelta? Senza elementi indicati, sempre. */
    public static function stepApplies(WorkOrderTypeStep $step, ?array $chosen): bool
    {
        $only = self::parse($step->elementIds);

        return $chosen === null || $only === [] || array_intersect($only, $chosen) !== [];
    }
}
