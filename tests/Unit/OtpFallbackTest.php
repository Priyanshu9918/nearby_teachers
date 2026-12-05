<?php

namespace Tests\Unit;

use App\Services\OtpDelivery;
use App\Services\OtpSmsSender;
use App\Services\OtpWhatsAppSender;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OtpFallbackTest extends TestCase
{
    public function test_sms_success_does_not_submit_whatsapp(): void
    {
        config(['services.nearby_teacher.otp_delivery_channels' => 'sms,whatsapp',
            'services.nearby_teacher.otp_test_mode' => false]);
        config(['services.nearby_teacher.otp_sms_provider' => 'msg91',
            'services.nearby_teacher.msg91_auth_key' => 'test',
            'services.nearby_teacher.msg91_template_id' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['control.msg91.com/*' => Http::response(['success' => true])]);
        $result = app(OtpDelivery::class)->send('+919876543210', '123456', 'IN');
        $this->assertSame('accepted', $result['channels']['sms']['status']);
        $this->assertArrayNotHasKey('whatsapp', $result['channels']);
        Http::assertSentCount(1);
    }
    public function test_whatsapp_remains_held_even_when_sms_submission_fails(): void
    {
        config(['services.nearby_teacher.otp_delivery_channels' => 'sms,whatsapp',
            'services.nearby_teacher.otp_test_mode' => false,
            'services.nearby_teacher.otp_sms_provider' => 'msg91',
            'services.nearby_teacher.msg91_auth_key' => 'test',
            'services.nearby_teacher.msg91_template_id' => 'test']);
        Http::preventStrayRequests();
        Http::fake(['control.msg91.com/*' => Http::response([], 500)]);
        $result = app(OtpDelivery::class)->send('+919876543210', '123456', 'IN');
        $this->assertSame('failed', $result['channels']['sms']['status']);
        $this->assertArrayNotHasKey('whatsapp', $result['channels']);
        Http::assertSentCount(1);
    }

}
