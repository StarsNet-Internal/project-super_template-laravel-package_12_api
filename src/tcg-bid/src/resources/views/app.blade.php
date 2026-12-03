<!DOCTYPE html>
<html lang="en">
  <body>
    @foreach ($components as $component)
    <x-dynamic namespace="tcg-bid" :data="$component" />
    @endforeach
  </body>
</html>
