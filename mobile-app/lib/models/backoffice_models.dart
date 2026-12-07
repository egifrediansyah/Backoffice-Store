import 'package:intl/intl.dart';

String formatRupiah(num value) {
  return NumberFormat.currency(locale: 'id_ID', symbol: 'Rp ', decimalDigits: 0).format(value);
}

class BackofficeUser {
  final int id;
  final String name;
  final String email;
  final String role;
  final String roleLabel;
  final bool isOwner;
  final List<String> permissions;

  BackofficeUser({
    required this.id,
    required this.name,
    required this.email,
    required this.role,
    required this.roleLabel,
    required this.isOwner,
    required this.permissions,
  });

  bool can(String permission) => isOwner || permissions.contains(permission);

  factory BackofficeUser.fromJson(Map<String, dynamic> json) => BackofficeUser(
        id: json['id'] as int,
        name: (json['name'] ?? '').toString(),
        email: (json['email'] ?? '').toString(),
        role: (json['role'] ?? '').toString(),
        roleLabel: (json['role_label'] ?? '').toString(),
        isOwner: json['is_owner'] == true,
        permissions: List<String>.from(json['permissions'] ?? const []),
      );
}

class OrderItem {
  final int id;
  final String invoiceNo;
  final String customerPhone;
  final String productCode;
  final String productName;
  final String game;
  final String accountLabel;
  final int sellPrice;
  final int? netProfit;
  final String paymentStatus;
  final String orderStatus;
  final String? serialNumber;
  final String? failReason;

  OrderItem({
    required this.id,
    required this.invoiceNo,
    required this.customerPhone,
    required this.productCode,
    required this.productName,
    required this.game,
    required this.accountLabel,
    required this.sellPrice,
    this.netProfit,
    required this.paymentStatus,
    required this.orderStatus,
    this.serialNumber,
    this.failReason,
  });

  factory OrderItem.fromJson(Map<String, dynamic> json) => OrderItem(
        id: json['id'] as int,
        invoiceNo: (json['invoice_no'] ?? '').toString(),
        customerPhone: (json['customer_phone'] ?? '').toString(),
        productCode: (json['product_code'] ?? '').toString(),
        productName: (json['product_name'] ?? '').toString(),
        game: (json['game'] ?? 'Mobile Legends').toString(),
        accountLabel: (json['account_label'] ?? '').toString(),
        sellPrice: (json['sell_price'] as num?)?.toInt() ?? 0,
        netProfit: (json['net_profit'] as num?)?.toInt(),
        paymentStatus: (json['payment_status'] ?? '').toString(),
        orderStatus: (json['order_status'] ?? '').toString(),
        serialNumber: json['serial_number']?.toString(),
        failReason: json['fail_reason']?.toString(),
      );
}

class ChatSessionItem {
  final String phone;
  final String? customerName;
  final String state;
  final bool isBotPaused;

  ChatSessionItem({
    required this.phone,
    this.customerName,
    required this.state,
    required this.isBotPaused,
  });

  factory ChatSessionItem.fromJson(Map<String, dynamic> json) => ChatSessionItem(
        phone: (json['phone'] ?? '').toString(),
        customerName: json['customer_name']?.toString(),
        state: (json['state'] ?? 'IDLE').toString(),
        isBotPaused: json['is_bot_paused'] == true,
      );
}

class ChatMessageItem {
  final int id;
  final String direction;
  final String senderType;
  final String message;
  final String? mediaUrl;
  final String mediaType;

  ChatMessageItem({
    required this.id,
    required this.direction,
    required this.senderType,
    required this.message,
    this.mediaUrl,
    required this.mediaType,
  });

  factory ChatMessageItem.fromJson(Map<String, dynamic> json) => ChatMessageItem(
        id: json['id'] as int,
        direction: (json['direction'] ?? 'IN').toString(),
        senderType: (json['sender_type'] ?? 'USER').toString(),
        message: (json['message'] ?? '').toString(),
        mediaUrl: json['media_url']?.toString(),
        mediaType: (json['media_type'] ?? 'none').toString(),
      );
}

class ProductItem {
  final int id;
  final String code;
  final String game;
  final String name;
  final String region;
  final int sellPrice;
  final bool isActive;
  final bool showInBot;

  ProductItem({
    required this.id,
    required this.code,
    required this.game,
    required this.name,
    required this.region,
    required this.sellPrice,
    required this.isActive,
    required this.showInBot,
  });

  factory ProductItem.fromJson(Map<String, dynamic> json) => ProductItem(
        id: json['id'] as int,
        code: (json['code'] ?? '').toString(),
        game: (json['game'] ?? 'Mobile Legends').toString(),
        name: (json['name'] ?? '').toString(),
        region: (json['region'] ?? 'ID').toString(),
        sellPrice: (json['sell_price'] as num?)?.toInt() ?? 0,
        isActive: json['is_active'] == true,
        showInBot: json['show_in_bot'] == true,
      );
}
