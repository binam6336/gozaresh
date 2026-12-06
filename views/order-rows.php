          <?php foreach ($reportPage as $order): ?>
            <tr data-barcode="<?= h($order['barcode']) ?>"
                data-method="<?= h(\Tapin\Values::label($order['method'])) ?>"
                data-status="<?= h(\Tapin\Values::label($order['status'])) ?>"
                data-date="<?= h(\Tapin\Values::jalaliDateKey($order['date'])) ?>">
              <td><?= h($order['row']) ?></td><td dir="ltr"><?= h($order['barcode']) ?></td>
              <td dir="ltr"><?= h($order['date']) ?></td><td><?= h($order['method']) ?></td><td><?= h($order['status']) ?></td>
              <?php foreach (['T', 'S', 'tapin', 'goods', 'U', 'W', 'packaging'] as $key): ?>
                <td><bdi><?= h(rial($order['metrics'][$key] ?? null)) ?></bdi></td>
              <?php endforeach; ?>
              <?php foreach (['debit','credit','net'] as $key): ?>
                <td><bdi><?= h(rial($order['errors'] === [] ? $order[$key] : null)) ?></bdi></td>
              <?php endforeach; ?>
              <td class="events">
                <?php if ($order['errors'] !== []): ?>
                  <?= h(implode('، ', $order['errors'])) ?>
                <?php elseif ($order['events'] === []): ?>
                  <?= h($order['note'] ?? 'رویداد مالی ندارد.') ?>
                <?php else: ?>
                  <ul><?php foreach ($order['events'] as $event): ?>
                    <li><?= h($event['reason']) ?> <bdi><?= h(rial($event['direction'] * $event['amount'])) ?></bdi></li>
                  <?php endforeach; ?></ul>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
