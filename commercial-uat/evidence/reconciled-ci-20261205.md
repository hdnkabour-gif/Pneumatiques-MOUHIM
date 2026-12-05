# Exact-base CI evidence (not new runs)
Run 46764186046, job 143060362862, HEAD 641dcf177b558b6af6417469a992cbb9daa64323, SUCCESS. Reviewed source at exact HEAD. Existing UAT evidence remains separate.

```text
2026-12-01T22:53:31.9953528Z   ✓ it denies the seller management pages with ('/admin/sites/create')   0.47s  
2026-12-01T22:53:31.9955961Z   ✓ it denies the seller management pages with ('/admin/users')          0.51s  
2026-12-01T22:53:31.9958493Z   ✓ it denies the seller management pages with ('/admin/users/create')   0.53s  
2026-12-01T22:53:31.9961184Z   ✓ it denies the seller management pages with ('/admin/roles')          0.47s  
2026-12-01T22:53:31.9963872Z   ✓ it denies the seller management pages with ('/admin/company-setting… 0.54s  
2026-12-01T22:53:31.9966289Z   ✓ it denies the seller management pages with ('/admin/activities')     0.49s  
2026-12-01T22:53:31.9969153Z   ✓ it denies the storekeeper management pages with ('/admin/users/crea… 0.47s  
2026-12-01T22:53:31.9971748Z   ✓ it denies the storekeeper management pages with ('/admin/roles')     0.57s  
2026-12-01T22:53:31.9974329Z   ✓ it denies the storekeeper management pages with ('/admin/company-se… 0.47s  
2026-12-01T22:53:31.9976850Z   ✓ it denies the storekeeper management pages with ('/admin/activities… 0.55s  
2026-12-01T22:53:54.1814729Z   ✓ it creates the five default roles with every permission for the own… 0.53s  
2026-12-01T22:53:54.1818680Z   ✓ it gives the technician no administration permission                 0.50s  
2026-12-01T22:54:13.1902328Z   ✓ it lets every role log in with (App\Enums\RoleName Enum (Owner, 'ow… 0.72s  
2026-12-01T22:54:13.1904665Z   ✓ it lets every role log in with (App\Enums\RoleName Enum (SiteManage… 0.75s  
2026-12-01T22:54:13.1906982Z   ✓ it lets every role log in with (App\Enums\RoleName Enum (Seller, 's… 0.75s  
2026-12-01T22:54:13.1909199Z   ✓ it lets every role log in with (App\Enums\RoleName Enum (Storekeepe… 0.72s  
2026-12-01T22:54:13.1911662Z   ✓ it lets every role log in with (App\Enums\RoleName Enum (Technician… 0.77s  
2026-12-01T22:56:01.3029201Z   ✓ it computes what must be in the drawer: float + cash in − expenses…  0.72s  
2026-12-01T22:56:01.3032734Z   ✓ it closes the day with the gap, locks it, and only the owner reopen… 0.84s  
2026-12-01T22:57:25.8150627Z   ✓ it keeps sale pages away from technicians and storekeepers, even by… 0.69s  
2026-12-01T22:57:43.0247392Z   ✓ it cannot receive a transfer twice                                   0.70s  
2026-12-01T22:57:43.0254552Z   ✓ it refuses a transfer by a user without the permission or the site   0.67s  
```

Reconciliation: PM-UAT-01: PN01 Actions and seller browser 403; exact-base CI all five roles login, direct management restrictions and role permissions
PM-UAT-12: PN12 7/3, conserved 10; exact-base CI duplicate reception refused; locked status check before stock mutation in ReceiveTransferAction
PM-UAT-15: PN15 200+1000−500=700; exact-base CI count490 vs expected500 difference−10, reason required and owner-only reopen
