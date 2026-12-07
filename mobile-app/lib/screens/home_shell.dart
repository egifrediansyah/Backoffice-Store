import 'package:flutter/material.dart';
import '../core/api_client.dart';
import '../models/backoffice_models.dart';

class HomeShell extends StatefulWidget {
  final ApiClient api;
  final BackofficeUser user;
  final VoidCallback onLoggedOut;

  const HomeShell({
    super.key,
    required this.api,
    required this.user,
    required this.onLoggedOut,
  });

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  int _index = 0;

  @override
  Widget build(BuildContext context) {
    final tabs = <({String label, IconData icon, Widget page})>[
      if (widget.user.can('dashboard'))
        (label: 'Ringkas', icon: Icons.dashboard_rounded, page: _DashboardTab(api: widget.api, user: widget.user)),
      if (widget.user.can('transactions.view'))
        (label: 'Order', icon: Icons.receipt_long_rounded, page: _OrdersTab(api: widget.api, user: widget.user)),
      if (widget.user.can('inbox'))
        (label: 'Inbox WA', icon: Icons.chat_bubble_rounded, page: _InboxTab(api: widget.api)),
      if (widget.user.can('products.view'))
        (label: 'Katalog', icon: Icons.videogame_asset_rounded, page: _ProductsTab(api: widget.api, user: widget.user)),
    ];

    if (tabs.isEmpty) {
      tabs.add((
        label: 'Akun',
        icon: Icons.person_rounded,
        page: Center(child: Text('Login sebagai ${widget.user.name} (${widget.user.roleLabel})')),
      ));
    }

    final safeIndex = _index.clamp(0, tabs.length - 1);

    return Scaffold(
      appBar: AppBar(
        title: Text(tabs[safeIndex].label, style: const TextStyle(fontWeight: FontWeight.bold)),
        actions: [
          Padding(
            padding: const EdgeInsets.only(right: 8),
            child: Center(
              child: Chip(
                label: Text(widget.user.role.toUpperCase(), style: const TextStyle(fontSize: 10)),
                visualDensity: VisualDensity.compact,
              ),
            ),
          ),
          IconButton(
            icon: const Icon(Icons.logout_rounded),
            tooltip: 'Logout',
            onPressed: () async {
              try {
                await widget.api.post('/auth/logout');
              } catch (_) {}
              await widget.api.setToken(null);
              widget.onLoggedOut();
            },
          ),
        ],
      ),
      body: tabs[safeIndex].page,
      bottomNavigationBar: tabs.length > 1
          ? NavigationBar(
              selectedIndex: safeIndex,
              onDestinationSelected: (i) => setState(() => _index = i),
              destinations: tabs
                  .map((t) => NavigationDestination(icon: Icon(t.icon), label: t.label))
                  .toList(),
            )
          : null,
    );
  }
}

class _DashboardTab extends StatefulWidget {
  final ApiClient api;
  final BackofficeUser user;

  const _DashboardTab({required this.api, required this.user});

  @override
  State<_DashboardTab> createState() => _DashboardTabState();
}

class _DashboardTabState extends State<_DashboardTab> {
  Map<String, dynamic>? _data;
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final res = await widget.api.get('/dashboard');
      setState(() => _data = res);
    } catch (e) {
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_error != null) return Center(child: Text(_error!));

    final stats = (_data?['stats'] as Map<String, dynamic>?) ?? {};
    final isOwner = _data?['is_owner'] == true;
    final balance = (_data?['balance'] as Map<String, dynamic>?) ?? {};

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (balance['ok'] == true && balance['amount'] != null)
            Card(
              color: const Color(0xFFECFDF5),
              child: ListTile(
                leading: const Icon(Icons.account_balance_wallet_rounded, color: Color(0xFF047857)),
                title: const Text('Saldo TokoVoucher', style: TextStyle(fontSize: 12)),
                subtitle: Text(
                  formatRupiah(balance['amount'] as num),
                  style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: Color(0xFF065F46)),
                ),
              ),
            ),
          const SizedBox(height: 8),
          if (isOwner)
            Card(
              color: const Color(0xFF1E1B4B),
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'AKUMULASI ${(stats['month_label'] ?? 'BULAN INI').toString().toUpperCase()}',
                      style: const TextStyle(color: Color(0xFFA5B4FC), fontSize: 11, fontWeight: FontWeight.bold),
                    ),
                    const SizedBox(height: 10),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        _metric('Omzet', formatRupiah((stats['month_revenue'] ?? 0) as num), Colors.white),
                        _metric('Profit', formatRupiah((stats['month_profit'] ?? 0) as num), const Color(0xFF34D399)),
                        _metric('Sukses', '${stats['month_success_count'] ?? 0}', const Color(0xFFC7D2FE)),
                      ],
                    ),
                  ],
                ),
              ),
            ),
          const SizedBox(height: 8),
          GridView.count(
            crossAxisCount: 2,
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            childAspectRatio: 1.9,
            mainAxisSpacing: 8,
            crossAxisSpacing: 8,
            children: [
              if (isOwner) _statCard('Omset Hari Ini', formatRupiah((stats['today_revenue'] ?? 0) as num)),
              if (isOwner) _statCard('Profit Hari Ini', formatRupiah((stats['today_profit'] ?? 0) as num)),
              _statCard('Order Sukses Hari Ini', '${stats['today_success_count'] ?? 0}'),
              _statCard('Perlu Tindakan', '${stats['attention_count'] ?? 0}', highlight: ((stats['attention_count'] ?? 0) as num) > 0),
              _statCard('Chat Mode CS', '${stats['paused_chats'] ?? 0}'),
            ],
          ),
        ],
      ),
    );
  }

  Widget _metric(String label, String value, Color color) => Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: const TextStyle(color: Color(0xFFCBD5E1), fontSize: 11)),
          Text(value, style: TextStyle(color: color, fontSize: 15, fontWeight: FontWeight.bold)),
        ],
      );

  Widget _statCard(String title, String value, {bool highlight = false}) => Card(
        color: highlight ? const Color(0xFFFFF1F2) : Colors.white,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Text(title, style: const TextStyle(fontSize: 11, color: Color(0xFF64748B))),
              const SizedBox(height: 4),
              Text(value, style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: highlight ? const Color(0xFFBE123C) : const Color(0xFF0F172A))),
            ],
          ),
        ),
      );
}

class _OrdersTab extends StatefulWidget {
  final ApiClient api;
  final BackofficeUser user;

  const _OrdersTab({required this.api, required this.user});

  @override
  State<_OrdersTab> createState() => _OrdersTabState();
}

class _OrdersTabState extends State<_OrdersTab> {
  String _tab = 'needs_action';
  List<OrderItem> _orders = [];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final res = await widget.api.get('/transactions', query: {'tab': _tab});
      final list = (res['data'] as List<dynamic>? ?? [])
          .map((e) => OrderItem.fromJson(e as Map<String, dynamic>))
          .toList();
      setState(() => _orders = list);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      children: [
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            children: [
              for (final entry in {
                'needs_action': 'Perlu Tindakan',
                'unpaid': 'Belum Bayar',
                'success': 'Sukses',
                'all': 'Semua',
              }.entries)
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(
                    label: Text(entry.value),
                    selected: _tab == entry.key,
                    onSelected: (_) {
                      _tab = entry.key;
                      _load();
                    },
                  ),
                ),
            ],
          ),
        ),
        Expanded(
          child: _loading
              ? const Center(child: CircularProgressIndicator())
              : RefreshIndicator(
                  onRefresh: _load,
                  child: _orders.isEmpty
                      ? ListView(children: const [SizedBox(height: 120), Center(child: Text('Tidak ada transaksi pada tab ini.'))])
                      : ListView.builder(
                          padding: const EdgeInsets.all(12),
                          itemCount: _orders.length,
                          itemBuilder: (_, i) {
                            final o = _orders[i];
                            return Card(
                              child: ListTile(
                                title: Text('${o.invoiceNo} · ${o.productCode}', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
                                subtitle: Text('${o.game} (${o.accountLabel})\n${o.paymentStatus} · ${o.orderStatus}', style: const TextStyle(fontSize: 12)),
                                trailing: Text(formatRupiah(o.sellPrice), style: const TextStyle(fontWeight: FontWeight.bold)),
                              ),
                            );
                          },
                        ),
                ),
        ),
      ],
    );
  }
}

class _InboxTab extends StatefulWidget {
  final ApiClient api;

  const _InboxTab({required this.api});

  @override
  State<_InboxTab> createState() => _InboxTabState();
}

class _InboxTabState extends State<_InboxTab> {
  List<ChatSessionItem> _sessions = [];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final res = await widget.api.get('/inbox');
      final list = (res['data'] as List<dynamic>? ?? [])
          .map((e) => ChatSessionItem.fromJson(e as Map<String, dynamic>))
          .toList();
      setState(() => _sessions = list);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView.builder(
        padding: const EdgeInsets.all(12),
        itemCount: _sessions.length,
        itemBuilder: (_, i) {
          final s = _sessions[i];
          return Card(
            child: ListTile(
              title: Text(s.customerName ?? s.phone, style: const TextStyle(fontWeight: FontWeight.bold)),
              subtitle: Text('${s.phone} · ${s.state}'),
              trailing: s.isBotPaused
                  ? const Chip(label: Text('CS Manual', style: TextStyle(fontSize: 10)), backgroundColor: Color(0xFFFEF3C7))
                  : null,
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => _ChatRoomPage(api: widget.api, phone: s.phone, title: s.customerName ?? s.phone)),
              ),
            ),
          );
        },
      ),
    );
  }
}

class _ChatRoomPage extends StatefulWidget {
  final ApiClient api;
  final String phone;
  final String title;

  const _ChatRoomPage({required this.api, required this.phone, required this.title});

  @override
  State<_ChatRoomPage> createState() => _ChatRoomPageState();
}

class _ChatRoomPageState extends State<_ChatRoomPage> {
  List<ChatMessageItem> _messages = [];
  final _replyCtrl = TextEditingController();
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _replyCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final res = await widget.api.get('/inbox/${widget.phone}');
      final list = (res['messages'] as List<dynamic>? ?? [])
          .map((e) => ChatMessageItem.fromJson(e as Map<String, dynamic>))
          .toList();
      setState(() => _messages = list);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _send() async {
    final text = _replyCtrl.text.trim();
    if (text.isEmpty) return;
    _replyCtrl.clear();
    await widget.api.post('/inbox/${widget.phone}/reply', body: {'message': text});
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      body: Column(
        children: [
          Expanded(
            child: _loading
                ? const Center(child: CircularProgressIndicator())
                : ListView.builder(
                    padding: const EdgeInsets.all(12),
                    itemCount: _messages.length,
                    itemBuilder: (_, i) {
                      final m = _messages[i];
                      final isOut = m.direction == 'OUT';
                      return Align(
                        alignment: isOut ? Alignment.centerRight : Alignment.centerLeft,
                        child: Container(
                          margin: const EdgeInsets.symmetric(vertical: 4),
                          padding: const EdgeInsets.all(10),
                          constraints: const BoxConstraints(maxWidth: 300),
                          decoration: BoxDecoration(
                            color: isOut ? const Color(0xFF4F46E5) : Colors.white,
                            borderRadius: BorderRadius.circular(14),
                            border: isOut ? null : Border.all(color: const Color(0xFFE2E8F0)),
                          ),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              if (m.message.isNotEmpty)
                                Text(m.message, style: TextStyle(color: isOut ? Colors.white : Colors.black87, fontSize: 13)),
                              if (m.mediaType == 'image' && m.mediaUrl != null) ...[
                                const SizedBox(height: 6),
                                ClipRRect(
                                  borderRadius: BorderRadius.circular(8),
                                  child: Image.network(m.mediaUrl!, height: 180, fit: BoxFit.cover),
                                ),
                              ],
                            ],
                          ),
                        ),
                      );
                    },
                  ),
          ),
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(8),
              child: Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _replyCtrl,
                      decoration: const InputDecoration(hintText: 'Balas chat WhatsApp...', border: OutlineInputBorder()),
                    ),
                  ),
                  const SizedBox(width: 8),
                  FilledButton(onPressed: _send, child: const Text('Kirim')),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _ProductsTab extends StatefulWidget {
  final ApiClient api;
  final BackofficeUser user;

  const _ProductsTab({required this.api, required this.user});

  @override
  State<_ProductsTab> createState() => _ProductsTabState();
}

class _ProductsTabState extends State<_ProductsTab> {
  List<ProductItem> _products = [];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final res = await widget.api.get('/products');
      final list = (res['data'] as List<dynamic>? ?? [])
          .map((e) => ProductItem.fromJson(e as Map<String, dynamic>))
          .toList();
      setState(() => _products = list);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());

    return RefreshIndicator(
      onRefresh: _load,
      child: ListView.builder(
        padding: const EdgeInsets.all(12),
        itemCount: _products.length,
        itemBuilder: (_, i) {
          final p = _products[i];
          return Card(
            child: ListTile(
              title: Text('${p.game} · ${p.name}', style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 13)),
              subtitle: Text('${p.code} (${p.region}) · ${formatRupiah(p.sellPrice)}'),
              trailing: widget.user.can('products.manage')
                  ? Switch(
                      value: p.showInBot,
                      onChanged: (val) async {
                        await widget.api.put('/products/${p.id}', body: {'show_in_bot': val});
                        _load();
                      },
                    )
                  : null,
            ),
          );
        },
      ),
    );
  }
}
