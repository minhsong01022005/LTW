<?php
// dashboard/index.php – trang tổng quan (chỉ admin): 4 chỉ số chính, biểu đồ giá trị mua theo ngày/tháng (đã trả / còn nợ),
// top 10 nhà cung cấp mua nhiều nhất, top 10 còn nợ nhiều nhất, 5 nhà cung cấp được đánh giá cao nhất và số nhà cung cấp theo danh mục.
// Trang chỉ đọc database rồi in số liệu ra; "giá trị mua" là tổng total_amount của mọi hóa đơn (đã trả hay chưa đều tính).
require_once __DIR__ . "/../includes/config.php";
requireLogin();

// Số tiền gọn: 1760000000 -> "1,76 tỷ"; 564000000 -> "564 tr"; 10500000 -> "10,5 tr"
function shortMoney($amount)
{
    $n = (float) $amount;
    $fmt = function ($v) {
        return rtrim(rtrim(number_format(round($v, 2), 2, ",", "."), "0"), ",");
    };
    if (abs($n) >= 1e9) {
        return $fmt($n / 1e9) . " tỷ";
    }
    if (abs($n) >= 1e6) {
        return $fmt($n / 1e6) . " tr";
    }
    if (abs($n) >= 1e3) {
        return $fmt($n / 1e3) . " k";
    }
    return $fmt($n);
}

// ----- Số nhà cung cấp theo trạng thái -----
$counts = array_column(getAll("SELECT status, COUNT(*) AS n FROM suppliers GROUP BY status"), "n", "status");
$byStatus = [
    "active"      => (int) ($counts["active"] ?? 0),
    "inactive"    => (int) ($counts["inactive"] ?? 0),
    "blacklisted" => (int) ($counts["blacklisted"] ?? 0),
];
$supplierTotal = array_sum($byStatus);

// ----- Công nợ: tổng còn nợ, số hóa đơn quá hạn, sắp đến hạn (dùng chung quy tắc với trang giao dịch) -----
$debt = getOne(
    "SELECT COALESCE(SUM(t.remaining_amount), 0) AS remaining,
            COALESCE(SUM(CASE WHEN " . overdueSql() . " THEN 1 ELSE 0 END), 0) AS overdue,
            COALESCE(SUM(CASE WHEN " . overdueSql() . " THEN t.remaining_amount ELSE 0 END), 0) AS overdue_amount,
            COALESCE(SUM(CASE WHEN " . dueSoonSql() . " THEN 1 ELSE 0 END), 0) AS due_soon
     FROM supply_transactions t"
);
$topDebt = getAll(
    "SELECT s.supplier_id, s.supplier_name, SUM(t.remaining_amount) AS remaining
     FROM supply_transactions t JOIN suppliers s ON s.supplier_id = t.supplier_id
     GROUP BY s.supplier_id, s.supplier_name
     HAVING SUM(t.remaining_amount) > 0
     ORDER BY remaining DESC, s.supplier_id
     LIMIT 10"
);
$topBuy = getAll(
    "SELECT s.supplier_id, s.supplier_name, SUM(t.total_amount) AS total
     FROM supply_transactions t JOIN suppliers s ON s.supplier_id = t.supplier_id
     GROUP BY s.supplier_id, s.supplier_name
     ORDER BY total DESC, s.supplier_id
     LIMIT 10"
);
$sum = getOne("SELECT COALESCE(SUM(total_amount), 0) AS total, COALESCE(SUM(paid_amount), 0) AS paid FROM supply_transactions");
$avgRating = getOne("SELECT AVG(avg_rating) AS r FROM suppliers WHERE avg_rating > 0");
$topRated = getAll("SELECT supplier_code, supplier_name, avg_rating FROM suppliers WHERE avg_rating > 0 ORDER BY avg_rating DESC, supplier_id LIMIT 5");
$byCategory = getAll(
    "SELECT c.category_name, COUNT(s.supplier_id) AS n
     FROM supplier_categories c JOIN suppliers s ON s.category_id = c.category_id
     GROUP BY c.category_id, c.category_name ORDER BY n DESC, c.category_name"
);

// ----- Biểu đồ giá trị mua: chọn kỳ (tháng này / tháng trước / năm nay) -----
$periods = ["this_month" => "Tháng này", "last_month" => "Tháng trước", "this_year" => "Năm nay"];
$period = $_GET["period"] ?? "this_month";
if (!isset($periods[$period])) {
    $period = "this_month";
}
if ($period === "this_year") {
    $from = date("Y-01-01");
    $to = date("Y-12-31");
    $groupExpr = "MONTH(transaction_date)";
    $slots = range(1, 12);
} else {
    $first = $period === "last_month" ? date("Y-m-01", strtotime("first day of last month")) : date("Y-m-01");
    $from = $first;
    $to = date("Y-m-t", strtotime($first));
    $groupExpr = "DAY(transaction_date)";
    $slots = range(1, (int) date("t", strtotime($first)));
}
$rows = getAll(
    "SELECT $groupExpr AS slot, SUM(paid_amount) AS paid, SUM(remaining_amount) AS rem
     FROM supply_transactions WHERE transaction_date BETWEEN :f AND :t GROUP BY slot",
    ["f" => $from, "t" => $to]
);
$bars = array_fill_keys($slots, ["paid" => 0.0, "rem" => 0.0]);
$periodTotal = 0.0;
foreach ($rows as $r) {
    $bars[(int) $r["slot"]] = ["paid" => (float) $r["paid"], "rem" => (float) $r["rem"]];
    $periodTotal += (float) $r["paid"] + (float) $r["rem"];
}
$peak = 0.0;
foreach ($bars as $b) {
    $peak = max($peak, $b["paid"] + $b["rem"]);
}
// Trục tung: bước "đẹp" (1, 2, 5 x 10^k) sao cho có khoảng 4-5 vạch
$step = 1e6;
if ($peak > 0) {
    $raw = $peak / 4;
    $pow = pow(10, floor(log10($raw)));
    foreach ([1, 2, 5, 10] as $m) {
        $step = $m * $pow;
        if ($step >= $raw) {
            break;
        }
    }
}
$ticks = (int) ceil(($peak > 0 ? $peak : $step) / $step);
$axisMax = $ticks * $step;

$maxBuy = $topBuy ? (float) $topBuy[0]["total"] : 0.0;
$maxDebt = $topDebt ? (float) $topDebt[0]["remaining"] : 0.0;
$maxCat = $byCategory ? (int) $byCategory[0]["n"] : 0;

$pageTitle = "Tổng quan";
include LAYOUT_DIR . "header.php";
pageHeader("Tổng quan", "Số liệu chung về nhà cung cấp, giá trị mua và công nợ.");
?>
<div class="dash-kpis mb-4">
    <div class="dash-kpi">
        <div class="dk-label">Tổng nhà cung cấp</div>
        <div class="dk-value"><?php echo $supplierTotal; ?></div>
        <div class="dk-sub"><?php echo $byStatus["active"]; ?> hoạt động · <?php echo $byStatus["inactive"]; ?> ngừng · <?php echo $byStatus["blacklisted"]; ?> đen</div>
    </div>
    <div class="dash-kpi">
        <div class="dk-label">Tổng giá trị mua</div>
        <div class="dk-value"><?php echo h(shortMoney($sum["total"])); ?></div>
        <div class="dk-sub">Đã trả <?php echo h(shortMoney($sum["paid"])); ?></div>
    </div>
    <a class="dash-kpi" href="<?php echo ROOT; ?>transactions/index.php">
        <div class="dk-label">Nợ cần trả</div>
        <div class="dk-value<?php echo (float) $debt["remaining"] > 0 ? " debt" : ""; ?>"><?php echo h(shortMoney($debt["remaining"])); ?></div>
        <div class="dk-sub">tổng công nợ hiện tại</div>
    </a>
    <a class="dash-kpi" href="<?php echo ROOT; ?>transactions/index.php?due=overdue">
        <div class="dk-label">Nợ quá hạn</div>
        <div class="dk-value<?php echo (int) $debt["overdue"] > 0 ? " debt" : ""; ?>"><?php echo h(shortMoney($debt["overdue_amount"])); ?></div>
        <div class="dk-sub"><?php echo (int) $debt["overdue"]; ?> hóa đơn · Đánh giá TB <?php echo $avgRating["r"] ? number_format((float) $avgRating["r"], 2, ".", "") : "—"; ?> ★</div>
    </a>
</div>

<div class="card mb-4">
    <div class="card-body p-4">
        <form method="get" class="dash-chart-head">
            <h2 class="dash-title">Giá trị mua hàng</h2>
            <span class="dash-chip"><?php echo h(shortMoney($periodTotal)); ?></span>
            <div class="dash-legend">
                <span><i class="dot dot-paid"></i>Đã thanh toán</span>
                <span><i class="dot dot-rem"></i>Còn nợ</span>
            </div>
            <select class="form-select dash-period" name="period" aria-label="Kỳ thống kê" onchange="this.form.submit()">
                <?php foreach ($periods as $k => $label) { ?>
                    <option value="<?php echo h($k); ?>"<?php echo $k === $period ? " selected" : ""; ?>><?php echo h($label); ?></option>
                <?php } ?>
            </select>
        </form>
        <div class="dash-chart">
            <div class="dc-axis">
                <?php for ($i = $ticks; $i >= 0; $i--) { ?>
                    <span style="bottom:<?php echo $i / $ticks * 100; ?>%"><?php echo h(shortMoney($i * $step)); ?></span>
                <?php } ?>
            </div>
            <div class="dc-plot">
                <?php for ($i = 0; $i <= $ticks; $i++) { ?>
                    <div class="dc-grid" style="bottom:<?php echo $i / $ticks * 100; ?>%"></div>
                <?php } ?>
                <div class="dc-cols">
                    <?php foreach ($bars as $slot => $b) { ?>
                        <?php $tot = $b["paid"] + $b["rem"]; ?>
                        <div class="dc-col" title="<?php echo h(sprintf("%02d", $slot) . ": đã trả " . formatMoney($b["paid"]) . ", còn nợ " . formatMoney($b["rem"])); ?>">
                            <div class="dc-stack" style="height:<?php echo $tot / $axisMax * 100; ?>%">
                                <span class="s-rem" style="flex-grow:<?php echo $b["rem"]; ?>"></span>
                                <span class="s-paid" style="flex-grow:<?php echo $b["paid"]; ?>"></span>
                            </div>
                            <div class="dc-x"><?php echo sprintf("%02d", $slot); ?></div>
                        </div>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body p-4">
            <h2 class="dash-title mb-3">Top 10 nhà cung cấp mua nhiều nhất</h2>
            <?php if (!$topBuy) { ?><p class="text-muted mb-0">Chưa có giao dịch</p><?php } ?>
            <?php foreach ($topBuy as $r) { ?>
                <div class="hbar">
                    <a class="hb-name" href="<?php echo ROOT; ?>transactions/index.php?supplier_id=<?php echo (int) $r["supplier_id"]; ?>" title="<?php echo h($r["supplier_name"]); ?>"><?php echo h($r["supplier_name"]); ?></a>
                    <span class="hb-track"><span class="hb-fill hb-blue" style="width:<?php echo $maxBuy > 0 ? (float) $r["total"] / $maxBuy * 100 : 0; ?>%"></span></span>
                    <span class="hb-val"><?php echo h(shortMoney($r["total"])); ?></span>
                </div>
            <?php } ?>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body p-4">
            <h2 class="dash-title mb-3">Top 10 nhà cung cấp còn nợ nhiều nhất</h2>
            <?php if (!$topDebt) { ?><p class="text-muted mb-0">Chưa có nhà cung cấp nào còn nợ</p><?php } ?>
            <?php foreach ($topDebt as $i => $r) { ?>
                <div class="hbar">
                    <a class="hb-name" href="<?php echo ROOT; ?>transactions/index.php?supplier_id=<?php echo (int) $r["supplier_id"]; ?>" title="<?php echo h($r["supplier_name"]); ?>"><?php echo h($r["supplier_name"]); ?></a>
                    <span class="hb-track"><span class="hb-fill <?php echo $i === 0 ? "hb-red" : "hb-amber"; ?>" style="width:<?php echo $maxDebt > 0 ? (float) $r["remaining"] / $maxDebt * 100 : 0; ?>%"></span></span>
                    <span class="hb-val"><?php echo h(shortMoney($r["remaining"])); ?></span>
                </div>
            <?php } ?>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body p-4">
            <h2 class="dash-title mb-3">Được đánh giá cao nhất</h2>
            <?php if (!$topRated) { ?><p class="text-muted mb-0">Chưa có đánh giá</p><?php } ?>
            <?php foreach ($topRated as $r) { ?>
                <div class="rated-row">
                    <span><?php echo h($r["supplier_code"] . " - " . $r["supplier_name"]); ?></span>
                    <span class="rated-score"><?php echo number_format((float) $r["avg_rating"], 2, ".", ""); ?> ★</span>
                </div>
            <?php } ?>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100"><div class="card-body p-4">
            <h2 class="dash-title mb-3">Nhà cung cấp theo danh mục</h2>
            <?php foreach ($byCategory as $r) { ?>
                <div class="hbar hbar-cat">
                    <span class="hb-name"><?php echo h($r["category_name"]); ?></span>
                    <span class="hb-track"><span class="hb-fill hb-brand" style="width:<?php echo $maxCat > 0 ? (int) $r["n"] / $maxCat * 100 : 0; ?>%"></span></span>
                    <span class="hb-val"><?php echo (int) $r["n"]; ?></span>
                </div>
            <?php } ?>
        </div></div>
    </div>
</div>
<?php include LAYOUT_DIR . "footer.php"; ?>
