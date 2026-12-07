import 'package:flutter/material.dart';
import 'core/api_client.dart';
import 'models/backoffice_models.dart';
import 'screens/home_shell.dart';
import 'screens/login_screen.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final api = ApiClient();
  await api.init();
  runApp(MystreBackofficeApp(api: api));
}

class MystreBackofficeApp extends StatefulWidget {
  final ApiClient api;

  const MystreBackofficeApp({super.key, required this.api});

  @override
  State<MystreBackofficeApp> createState() => _MystreBackofficeAppState();
}

class _MystreBackofficeAppState extends State<MystreBackofficeApp> {
  BackofficeUser? _user;
  bool _checking = true;

  @override
  void initState() {
    super.initState();
    _bootstrap();
  }

  Future<void> _bootstrap() async {
    if (!widget.api.hasToken) {
      setState(() => _checking = false);
      return;
    }

    try {
      final res = await widget.api.get('/auth/me');
      setState(() {
        _user = BackofficeUser.fromJson(res['user'] as Map<String, dynamic>);
        _checking = false;
      });
    } catch (_) {
      await widget.api.setToken(null);
      setState(() {
        _user = null;
        _checking = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'MYSTRÉ Backoffice',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xFF4F46E5)),
        useMaterial3: true,
        scaffoldBackgroundColor: const Color(0xFFF8FAFC),
      ),
      home: _checking
          ? const Scaffold(body: Center(child: CircularProgressIndicator()))
          : _user == null
              ? LoginScreen(
                  api: widget.api,
                  onLoggedIn: (user) => setState(() => _user = user),
                )
              : HomeShell(
                  api: widget.api,
                  user: _user!,
                  onLoggedOut: () => setState(() => _user = null),
                ),
    );
  }
}
