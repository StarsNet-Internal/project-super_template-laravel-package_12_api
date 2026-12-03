<div style="margin: 0px auto; max-width: 600px; background: white">
  <hr style="margin: 0 auto; max-width: 600px" />
  <table style="width: 100%">
    <tbody>
      <tr>
        <td style="padding: 10px 25px">
          <h1 style="margin: 0; font-size: 24px; font-weight: bold">
            {{ $data["title"] }}
          </h1>
        </td>
      </tr>
      <tr>
        <td style="padding: 10px 25px">
          <div style="font-size: 16px">
            <p style="margin: 0">{{ $data["mainCaption"] }}</p>
          </div>
        </td>
      </tr>
      <tr>
        <td style="padding: 10px 25px">
          <div style="font-size: 16px">
            <p style="margin: 0">
              {{ $data["codeCaption"] }}
              <span style="font-weight: bold">{{ $data["code"] }}</span>
            </p>
          </div>
        </td>
      </tr>
      <tr>
        <td style="padding: 10px 25px; word-break: break-word">
          <div style="line-height: 20px; color: black">
            {{ $data["warningCaption"] }}
          </div>
        </td>
      </tr>
    </tbody>
  </table>
  <hr style="margin: 0 auto; max-width: 600px" />
</div>
